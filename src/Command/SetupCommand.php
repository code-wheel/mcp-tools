<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Composer\Autoload\ClassLoader;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\mcp_tools\Service\ClientConfigGenerator;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * One step from a fresh site to a connected assistant.
 */
#[AsCommand(name: 'mcp-tools:setup', description: 'One step from a fresh site to a connected assistant.', aliases: ['mcp-setup'])]
class SetupCommand extends McpToolsCommandBase {

  /**
   * The submodules that change how calls behave: no bundle turns them on.
   *
   * The approval queue, the staging of AI writes in a workspace, the rules
   * on MCP Server's endpoint, the OAuth login, the MCP Server 1.x bridge,
   * the log of events, the Drupal AI bridge and the two transports (setup
   * adds the transport it is asked for).
   */
  private const NOT_IN_A_BUNDLE = [
    'mcp_tools_approval',
    'mcp_tools_workspaces',
    'mcp_tools_policy',
    'mcp_tools_oauth',
    'mcp_tools_mcp_server',
    'mcp_tools_observability',
    'mcp_tools_ai',
    'mcp_tools_remote',
    'mcp_tools_stdio',
  ];

  /**
   * The write limits setup turns on: room for a site build and an import.
   *
   * The benchmark's recipe site took about 30 calls; an import counts each
   * item. A limit already set higher stays.
   */
  public const SETUP_LIMITS = [
    'max_writes_per_minute' => 120,
    'max_writes_per_hour' => 2000,
    'max_deletes_per_hour' => 100,
    'max_structure_changes_per_hour' => 300,
  ];

  public function __construct(
    #[Autowire(service: 'config.factory')]
    protected readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
    #[Autowire(service: 'module_installer')]
    protected readonly ModuleInstallerInterface $moduleInstaller,
    #[Autowire(service: 'extension.list.module')]
    protected readonly ModuleExtensionList $moduleList,
    #[Autowire(param: 'app.root')]
    protected readonly string $appRoot,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('bundle', NULL, InputOption::VALUE_OPTIONAL, 'site-building (default), operations, or all', 'site-building');
    $this->addOption('other-modules', NULL, InputOption::VALUE_OPTIONAL, 'Comma-separated modules whose Tool API tools the server also offers', '');
    $this->addOption('no-limits', NULL, InputOption::VALUE_NONE, 'Write limits off (local work): turns off the limits MCP Tools ships with; limits the site set itself stay');
    $this->addOption('http', NULL, InputOption::VALUE_NONE, 'Also enable the HTTP endpoint (mcp_tools_remote)');
    $this->addOption('print', NULL, InputOption::VALUE_NONE, 'Print the client config alone on stdout; write no file');
    $this->addOption('path', NULL, InputOption::VALUE_OPTIONAL, 'The folder for .mcp.json, from where you run drush (default: the project root)', '');
    $this->addOption('uid', NULL, InputOption::VALUE_OPTIONAL, 'The user the tools run as over STDIO (default: the one .mcp.json names, else 1)', '');
    $this->setHelp(self::examples([
      'mcp-tools:setup' => 'Site-building tools, safe defaults, and .mcp.json for Claude Code',
      'mcp-tools:setup --bundle=all' => 'Every tool submodule this site can run',
      'mcp-tools:setup --other-modules=canvas_tools' => "Also offer another module's Tool API tools",
      'mcp-tools:setup --http' => 'Also the HTTP endpoint, for a remote site',
    ], "Enables the transport and a bundle of tool submodules, keeps the safety on (a yes before harm, the audit log), turns write limits on with room, offers other modules' Tool API tools when asked, and writes the client's .mcp.json (the servers already in it stay)."));
  }

  /**
   * The tool submodules of a bundle that are on this site's disk.
   *
   * @param string $bundle
   *   One of site-building, operations or all.
   * @param string[] $available
   *   The modules on disk.
   *
   * @return string[]
   *   Module names.
   *
   * @throws \InvalidArgumentException
   *   For a bundle there is not.
   */
  public static function setupBundle(string $bundle, array $available): array {
    $site = [
      'mcp_tools_structure',
      'mcp_tools_content',
      'mcp_tools_views',
      'mcp_tools_blocks',
      'mcp_tools_menus',
      'mcp_tools_users',
      'mcp_tools_media',
      'mcp_tools_undo',
      'mcp_tools_cache',
    ];
    $list = match ($bundle) {
      'site-building' => $site,
      'operations' => array_merge($site, ['mcp_tools_cron', 'mcp_tools_batch', 'mcp_tools_analysis', 'mcp_tools_config']),
      'all' => array_filter($available, fn(string $m): bool => str_starts_with($m, 'mcp_tools_') && !in_array($m, self::NOT_IN_A_BUNDLE, TRUE)),
      default => throw new \InvalidArgumentException("There is no bundle '$bundle': site-building, operations or all."),
    };
    return array_values(array_intersect($list, $available));
  }

  /**
   * The modules with Tool API tools that the names asked for stand for.
   *
   * A name is a module with tools and its submodules that have them too:
   * "tool_belt" is tool_belt_content, tool_belt_entity and the rest;
   * "droost" is droost, droost_build and the rest.
   *
   * @param string[] $asked
   *   The names asked for.
   * @param string[] $providers
   *   The modules that provide Tool API tools.
   *
   * @return array{0: string[], 1: string[]}
   *   The modules, and the names that stand for none.
   */
  public static function otherModulesOf(array $asked, array $providers): array {
    $modules = $unknown = [];
    foreach ($asked as $name) {
      $match = array_values(array_filter($providers, fn(string $p): bool => $p === $name || str_starts_with($p, $name . '_')));
      if ($match === []) {
        $unknown[] = $name;
      }
      $modules = array_merge($modules, $match);
    }
    return [array_values(array_unique($modules)), $unknown];
  }

  /**
   * The drupal.org projects of some modules (a module's own name if none).
   *
   * @param string[] $modules
   *   Module names.
   *
   * @return string[]
   *   Project names, once each.
   */
  private function projectsOf(array $modules): array {
    $projects = [];
    foreach ($modules as $module) {
      $info = $this->moduleList->exists($module) ? $this->moduleList->getExtensionInfo($module) : [];
      $projects[] = (string) ($info['project'] ?? $module);
    }
    return array_values(array_unique($projects));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    // With --print the config goes to stdout alone, so it can be piped into
    // a file; what was done goes to stderr.
    $io = empty($input->getOption('print')) ? $io : $io->getErrorStyle();
    $io->title('MCP Tools setup');
    $uidAsked = trim((string) ($input->getOption('uid') ?? ''));
    if ($uidAsked !== '' && !ctype_digit($uidAsked)) {
      $io->error("--uid takes a user ID (a number), not '$uidAsked'.");
      return self::FAILURE;
    }
    $own = self::ownSubmodulesOf(
      $this->moduleList->getPath('mcp_tools'),
      array_map(fn($extension): string => $extension->getPath(), $this->moduleList->getList()),
    );
    try {
      $bundle = self::setupBundle((string) ($input->getOption('bundle') ?: 'site-building'), $own);
    }
    catch (\InvalidArgumentException $e) {
      $io->error($e->getMessage());
      return self::FAILURE;
    }
    // Asked for before anything is changed.
    $asked = array_values(array_filter(array_map('trim', explode(',', (string) ($input->getOption('other-modules') ?? '')))));
    $providers = OtherModules::providers($this->toolManager);
    [$others, $unknown] = self::otherModulesOf($asked, array_keys($providers));
    if ($unknown !== []) {
      $io->error(sprintf(
        'No Tool API tools of %s on this site: enable the module first. Modules here with tools: %s.',
        implode(', ', $unknown),
        implode(', ', array_keys($providers)) ?: 'none',
      ));
      return self::FAILURE;
    }
    // Where the client config goes, also checked before anything is changed.
    $vendorDir = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2);
    $dir = $this->setupFolder((string) ($input->getOption('path') ?? ''), dirname($vendorDir));
    $file = rtrim($dir, '/') . '/.mcp.json';
    $existing = NULL;
    $readable = TRUE;
    if (empty($input->getOption('print'))) {
      $refusal = match (TRUE) {
        !is_dir($dir) => "There is no folder $dir for .mcp.json: give --path a folder that exists, or use --print.",
        file_exists($file) && !is_file($file) => "$file is not a file: move it, or use --print.",
        is_file($file) && !is_writable($file) => "$file cannot be written: change that, or use --print.",
        !file_exists($file) && !is_writable($dir) => "$dir cannot be written: give --path another folder, or use --print.",
        default => NULL,
      };
      if ($refusal !== NULL) {
        $io->error($refusal . ' Nothing was changed.');
        return self::FAILURE;
      }
      if (is_file($file)) {
        $raw = (string) file_get_contents($file);
        // As objects, so another server's empty object stays {}. An empty
        // file holds nothing to keep.
        $existing = trim($raw) === '' ? new \stdClass() : json_decode($raw);
        $readable = $existing instanceof \stdClass && (!isset($existing->mcpServers) || $existing->mcpServers instanceof \stdClass);
      }
    }

    // 1. The transport and the bundle. What the installs pull in (a
    // submodule's dependencies) is listed too.
    $this->configFactory->reset('core.extension');
    $before = array_keys((array) $this->configFactory->get('core.extension')->get('module'));
    $want = array_merge(['mcp_tools_stdio'], empty($input->getOption('http')) ? [] : ['mcp_tools_remote'], $bundle);
    $skipped = [];
    foreach ($want as $module) {
      // Read again each time: an install rebuilds the container, and this
      // object's services are the ones from before.
      $this->configFactory->reset('core.extension');
      if (isset($this->configFactory->get('core.extension')->get('module')[$module])) {
        continue;
      }
      try {
        $this->moduleInstaller->install([$module]);
      }
      catch (\Throwable $e) {
        $skipped[$module] = trim(strtok($e->getMessage(), "\n"));
      }
    }
    $this->configFactory->reset('core.extension');
    $enabled = array_values(array_diff(array_keys((array) $this->configFactory->get('core.extension')->get('module')), $before));

    // 2. The safety. Setup only tightens: it turns on the yes before harm,
    // the audit log, and write limits when they are off. A site set
    // stricter than a build needs (read-only, config-only, no write scope,
    // limits of its own: the production preset) stays as it is.
    $this->configFactory->reset('mcp_tools.settings');
    $settings = $this->configFactory->getEditable('mcp_tools.settings');
    $settings->set('access.confirm_destructive_tools', TRUE)
      ->set('access.audit_logging', TRUE);
    $limitsWereOn = (bool) $settings->get('rate_limiting.enabled');
    // The limits a new site ships with are setup's own: on such a site
    // they count as setup's, which --no-limits may turn off. Limits the
    // site set itself are never loosened.
    $shipped = $limitsWereOn;
    foreach (self::SETUP_LIMITS as $key => $value) {
      $shipped = $shipped && (int) $settings->get("rate_limiting.$key") === $value;
    }
    $noLimits = !empty($input->getOption('no-limits'));
    if (!$limitsWereOn && !$noLimits) {
      $settings->set('rate_limiting.enabled', TRUE);
      foreach (self::SETUP_LIMITS as $key => $value) {
        $settings->set("rate_limiting.$key", $value);
      }
    }
    elseif ($shipped && $noLimits) {
      $settings->set('rate_limiting.enabled', FALSE);
    }
    if ($others !== []) {
      $settings->set('access.other_modules', array_values(array_unique(array_merge((array) ($settings->get('access.other_modules') ?? []), $others))));
    }
    $settings->save();
    $scopes = (array) ($settings->get('access.allowed_scopes') ?: ['read']);
    $stricter = array_keys(array_filter([
      'read-only mode is on' => (bool) $settings->get('access.read_only_mode'),
      'config-only mode is on' => (bool) $settings->get('access.config_only_mode'),
      'the write scope is not allowed' => !in_array('write', $scopes, TRUE),
    ]));

    // 3. The client's config. A drupal entry already there is the user's:
    // it is kept whole (its scope, user, server profile, environment), and
    // only what this run asks for is added: the other modules' tools, and
    // the user when --uid is given. A new entry runs as --uid, else 1.
    $offersOthers = (array) ($settings->get('access.other_modules') ?? []) !== [];
    $kept = $readable && isset($existing->mcpServers->drupal) && $existing->mcpServers->drupal instanceof \stdClass;
    $added = [];
    $console = ClientConfigGenerator::consoleOf($vendorDir);
    $moved = FALSE;
    if ($kept) {
      $entry = $existing->mcpServers->drupal;
      // An entry from before Drush 15 starts a drush that no longer runs.
      if ($console === 'dr') {
        $moved = ClientConfigGenerator::moveToDr($entry, $vendorDir);
      }
      if (isset($entry->args) && is_array($entry->args)) {
        if ($offersOthers && !in_array('--all-tools', $entry->args, TRUE)) {
          $entry->args[] = '--all-tools';
          $added[] = '--all-tools';
        }
        if ($uidAsked !== '') {
          $entry->args = self::withUid($entry->args, $uidAsked);
          $added[] = "--uid=$uidAsked";
        }
      }
    }
    else {
      $entry = (new ClientConfigGenerator())->buildConfig($this->appRoot, (bool) getenv('IS_DDEV_PROJECT'), (bool) getenv('LANDO'), 'read,write', $uidAsked !== '' ? $uidAsked : '1', $vendorDir, $console)['mcpServers']['drupal'];
      if ($offersOthers) {
        $entry['args'][] = '--all-tools';
      }
    }
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
    $json = json_encode(['mcpServers' => ['drupal' => $entry]], $flags) . "\n";
    $written = FALSE;
    $failed = '';
    if (empty($input->getOption('print'))) {
      if (!$readable) {
        $io->warning("$file is not JSON this command can read (an object, its mcpServers an object): it is left as it is. The entry to add:");
      }
      else {
        $data = $existing ?? new \stdClass();
        if (!isset($data->mcpServers)) {
          $data->mcpServers = new \stdClass();
        }
        $data->mcpServers->drupal = $entry;
        $out = json_encode($data, $flags) . "\n";
        $written = self::writeWhole($file, $out);
        if (!$written) {
          // The whole file, so pasting it keeps the other servers.
          $failed = "Could not write $file. What it should hold:";
          $json = $out;
        }
      }
    }

    // 4. What was done.
    $io->section('Done');
    $io->text($enabled ? 'Enabled: ' . implode(', ', $enabled) : 'The submodules were enabled already.');
    foreach ($skipped as $module => $why) {
      $io->text("Not enabled: $module ($why)");
    }
    $io->text('On: a yes before anything destructive, and the audit log. Scopes allowed: ' . implode(', ', $scopes) . '.');
    if ($stricter !== []) {
      $io->warning('This site is set stricter than a site build needs (' . implode('; ', $stricter) . '), and setup leaves it so. To build with the assistant, change that at /admin/config/services/mcp-tools.');
    }
    $perMinute = (int) $settings->get('rate_limiting.max_writes_per_minute');
    $perHour = (int) $settings->get('rate_limiting.max_writes_per_hour');
    $io->text(match (TRUE) {
      $noLimits && ($shipped || !$limitsWereOn) => 'Write limits off (--no-limits).',
      $noLimits => sprintf('This site set its own write limits, and they stay: %d a minute, %d an hour (--no-limits turns off only the limits MCP Tools ships with).', $perMinute, $perHour),
      $limitsWereOn && !$shipped => sprintf('This site set its own write limits, and they stay as they are: %d a minute, %d an hour.', $perMinute, $perHour),
      default => sprintf('Write limits on: %d a minute, %d an hour (settings page, or --no-limits for local work).', $perMinute, $perHour),
    });
    if ($others !== []) {
      $io->text('Tools of other modules, under the same rules: ' . implode(', ', $this->projectsOf($others)) . '.');
    }
    $more = $this->projectsOf(array_diff(array_keys($providers), (array) ($settings->get('access.other_modules') ?? [])));
    if ($more !== []) {
      $io->text('Other modules here have Tool API tools too: add them with --other-modules=' . implode(',', $more) . '.');
    }
    if ($kept && $readable && empty($input->getOption('print'))) {
      $io->text('Kept the drupal entry already in .mcp.json, with its scope, user and options' . ($added ? '; added ' . implode(' and ', $added) : '') . '. To have setup write it new, remove that entry and run setup again.');
    }
    if ($moved === TRUE && $written) {
      $io->text("The entry started drush, which does not run commands on this site: it starts core's dr now.");
    }
    elseif ($moved === NULL) {
      $io->warning("The drupal entry in .mcp.json is one setup did not write this way, and it starts drush. This site has Drush 15 or later, or no Drush: if the entry is for this site, it starts no server. It is left as it is. Have it start $vendorDir/bin/dr (in a container, the path there) without Drush's own options (--root, -l, -y; --uri is --url), or remove the entry and run setup again.");
    }
    if ($written) {
      $io->success("Wrote $file. " . ($moved === NULL ? '' : "Open Claude Code in $dir and ask. ") . "Other clients: $console mcp-tools:client-config shows where theirs goes.");
    }
    else {
      if ($failed !== '') {
        $io->error($failed);
      }
      $output->write($json);
    }
    if (!empty($input->getOption('http'))) {
      $this->configFactory->reset('mcp_tools_remote.settings');
      $next = self::nextIndex((array) ($this->configFactory->get('mcp_tools_remote.settings')->get('allowed_origins') ?? []));
      $io->text('HTTP: choose the user the tools run as and make a key at /admin/config/services/mcp-tools/remote (the page gives the line to paste), or: ' . "$console mcp-tools:remote-setup && $console mcp-tools:remote-key-create --label=Claude --scopes=read,write");
      $io->text("For any address but localhost, add its exact host name under Allowed origins on that page, or: $console config:set mcp_tools_remote.settings allowed_origins.$next example.com. Until then the endpoint refuses it with a 403 and logs the host.");
    }
    return $failed === '' ? self::SUCCESS : self::FAILURE;
  }

  /**
   * This module's own submodules on disk, without test modules.
   *
   * Other projects' mcp_tools_* modules and the test modules a site sees
   * with extension_discovery_scan_tests on are not part of a bundle.
   *
   * @param string $ownPath
   *   The path of the mcp_tools module.
   * @param array<string, string> $paths
   *   The modules on disk: their paths, by name.
   *
   * @return string[]
   *   Module names.
   */
  public static function ownSubmodulesOf(string $ownPath, array $paths): array {
    $base = rtrim($ownPath, '/') . '/modules/';
    $own = [];
    foreach ($paths as $name => $path) {
      $path = rtrim($path, '/') . '/';
      if (str_starts_with($path, $base) && !str_contains(substr($path, strlen($base)), '/tests/')) {
        $own[] = (string) $name;
      }
    }
    return $own;
  }

  /**
   * A client entry's arguments with the user set to $uid.
   *
   * Takes out --uid=N and "--uid N", then adds --uid=$uid.
   *
   * @param array $args
   *   The entry's arguments.
   * @param string $uid
   *   The user ID.
   *
   * @return array
   *   The arguments.
   */
  public static function withUid(array $args, string $uid): array {
    $out = [];
    for ($i = 0, $n = count($args); $i < $n; $i++) {
      $arg = $args[$i];
      if ($arg === '--uid') {
        $i++;
        continue;
      }
      if (is_string($arg) && str_starts_with($arg, '--uid=')) {
        continue;
      }
      $out[] = $arg;
    }
    $out[] = "--uid=$uid";
    return $out;
  }

  /**
   * The index that adds an entry to a stored list (one past the highest).
   *
   * @param array $list
   *   The list as stored, which may have gaps after a delete.
   */
  public static function nextIndex(array $list): int {
    $keys = array_filter(array_keys($list), 'is_int');
    return $keys === [] ? 0 : max($keys) + 1;
  }

  /**
   * Writes a file whole, through a new file and a rename.
   *
   * A write cut off (a full disk) leaves the old file as it was. A link is
   * written through, so it stays a link.
   */
  private static function writeWhole(string $file, string $contents): bool {
    if (is_link($file)) {
      return @file_put_contents($file, $contents, LOCK_EX) === strlen($contents);
    }
    // The old file's permissions (tempnam() makes 0600).
    $mode = is_file($file) ? (fileperms($file) & 0777) : 0644;
    $tmp = @tempnam(dirname($file), '.mcp.json.');
    if ($tmp === FALSE) {
      return FALSE;
    }
    if (@file_put_contents($tmp, $contents) !== strlen($contents) || !@chmod($tmp, $mode) || !@rename($tmp, $file)) {
      @unlink($tmp);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * The folder for .mcp.json: a relative --path is from where the command ran.
   */
  private function setupFolder(string $path, string $default): string {
    return self::folderFrom($path, $default, $this->startFolder());
  }

  /**
   * The folder the command was started in.
   *
   * Drush and dr change to the web root before a command runs; the shell's
   * PWD is where it was started. The class for Drush asks Drush instead.
   */
  protected function startFolder(): string {
    return (string) (getenv('PWD') ?: getcwd());
  }

  /**
   * A --path as a folder: empty is the default, relative is from $cwd.
   *
   * @param string $path
   *   The --path given.
   * @param string $default
   *   The folder when none is given.
   * @param string $cwd
   *   The folder drush was started in.
   */
  public static function folderFrom(string $path, string $default, string $cwd): string {
    if ($path === '') {
      return $default;
    }
    if (preg_match('#^(/|\\\\\\\\|[A-Za-z]:[\\\\/])#', $path)) {
      return $path;
    }
    return rtrim($cwd, '/\\') . '/' . $path;
  }

}
