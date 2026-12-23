<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Command\SetupCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Drush mcp-tools:setup: from a fresh site to a connected assistant.
 *
 * It enables a bundle of tool submodules (never the ones that change how
 * calls behave), keeps the safety on, turns write limits on with room for a
 * site build and an import, offers other modules' Tool API tools when asked,
 * and writes the client's .mcp.json without dropping the servers in it.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class SetupCommandKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'foreign_tool_test'];

  /**
   * A folder that stands in for the project root.
   */
  private string $project;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools']);
    $this->project = sys_get_temp_dir() . '/mcp_tools_setup_' . bin2hex(random_bytes(6));
    mkdir($this->project);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    array_map('unlink', glob($this->project . '/{,.}*.json', GLOB_BRACE) ?: []);
    @rmdir($this->project);
    parent::tearDown();
  }

  /**
   * Runs the command; returns its exit code and what it printed.
   *
   * @return array{0: int, 1: string}
   *   The exit code and the output.
   */
  private function runSetup(array $options = []): array {
    $input = [];
    foreach ($options + [
      'bundle' => 'site-building',
      'other-modules' => '',
      'no-limits' => FALSE,
      'http' => FALSE,
      'print' => FALSE,
      'path' => $this->project,
      'uid' => '',
    ] as $name => $value) {
      // A flag that is off is not given.
      if ($value !== FALSE) {
        $input["--$name"] = $value;
      }
    }
    $tester = new CommandTester($this->container->get(SetupCommand::class));
    $code = $tester->execute($input);
    return [$code, $tester->getDisplay()];
  }

  /**
   * The bundle, the safety and the limits.
   */
  public function testABundleWithTheSafetyOn(): void {
    [$code, $said] = $this->runSetup();
    $this->assertSame(0, $code, $said);
    $modules = \Drupal::moduleHandler();
    foreach (['mcp_tools_stdio', 'mcp_tools_structure', 'mcp_tools_content', 'mcp_tools_undo'] as $module) {
      $this->assertTrue($modules->moduleExists($module), "$module was not enabled.");
    }
    $settings = \Drupal::config('mcp_tools.settings');
    $this->assertTrue((bool) $settings->get('access.confirm_destructive_tools'));
    $this->assertTrue((bool) $settings->get('access.audit_logging'));
    $this->assertTrue((bool) $settings->get('rate_limiting.enabled'), 'Write limits stayed off.');
    $this->assertGreaterThanOrEqual(120, (int) $settings->get('rate_limiting.max_writes_per_minute'), 'No room for a site build and an import.');
    $this->assertContains('write', (array) $settings->get('access.allowed_scopes'));
    $this->assertStringContainsString('mcp-tools:serve', (string) file_get_contents($this->project . '/.mcp.json'));
    $this->assertStringContainsString('.mcp.json', $said);
  }

  /**
   * Local work can keep the limits off.
   */
  public function testNoLimits(): void {
    [$code] = $this->runSetup(['no-limits' => TRUE]);
    $this->assertSame(0, $code);
    $this->assertFalse((bool) \Drupal::config('mcp_tools.settings')->get('rate_limiting.enabled'));
  }

  /**
   * A new site has write limits on before anyone runs setup, with room.
   *
   * Safe by default (strategy B1, 2026-12-08): `drush en mcp_tools` alone
   * gives the limits setup gives, so a site that skips setup is not left
   * without them. The shipped numbers are setup's, so the two cannot drift.
   */
  public function testANewSiteHasWriteLimitsOn(): void {
    $settings = \Drupal::config('mcp_tools.settings');
    $this->assertTrue((bool) $settings->get('rate_limiting.enabled'), 'A new site has write limits off.');
    foreach (SetupCommand::SETUP_LIMITS as $key => $value) {
      $this->assertSame($value, (int) $settings->get("rate_limiting.$key"), "rate_limiting.$key ships different from setup's.");
    }
    $this->assertFalse((bool) $settings->get('rate_limiting.trust_client_id_header'));
  }

  /**
   * --no-limits turns off only the limits MCP Tools shipped, never a site's.
   */
  public function testNoLimitsKeepsASitesOwnLimits(): void {
    \Drupal::configFactory()->getEditable('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 10)
      ->set('rate_limiting.max_writes_per_hour', 100)
      ->save();
    [$code, $said] = $this->runSetup(['no-limits' => TRUE]);
    $this->assertSame(0, $code, $said);
    $settings = \Drupal::config('mcp_tools.settings');
    $this->assertTrue((bool) $settings->get('rate_limiting.enabled'), '--no-limits turned off limits the site set.');
    $this->assertSame(10, (int) $settings->get('rate_limiting.max_writes_per_minute'));
    $this->assertStringContainsString('own write limits', $said, 'It did not say why the limits stayed.');
  }

  /**
   * Other modules' tools, in one step; a module that has none is refused.
   */
  public function testOtherModulesTools(): void {
    [$code, $said] = $this->runSetup(['other-modules' => 'no_such_module']);
    $this->assertNotSame(0, $code, 'A module with no Tool API tools was taken.');
    $this->assertStringContainsString('no_such_module', $said);
    $this->assertFileDoesNotExist($this->project . '/.mcp.json', 'It changed things before it refused.');

    [$code, $said] = $this->runSetup(['other-modules' => 'foreign_tool_test']);
    $this->assertSame(0, $code, $said);
    $this->assertSame(['foreign_tool_test'], \Drupal::config('mcp_tools.settings')->get('access.other_modules'));
    $config = json_decode((string) file_get_contents($this->project . '/.mcp.json'), TRUE);
    $this->assertContains('--all-tools', $config['mcpServers']['drupal']['args'], 'The client does not ask for the other modules\' tools.');
  }

  /**
   * The servers already in .mcp.json stay; a file it cannot read is left alone.
   */
  public function testTheClientConfigKeepsOtherServers(): void {
    file_put_contents($this->project . '/.mcp.json', json_encode(['mcpServers' => ['other' => ['command' => 'other-server']]]));
    [$code] = $this->runSetup();
    $this->assertSame(0, $code);
    $config = json_decode((string) file_get_contents($this->project . '/.mcp.json'), TRUE);
    $this->assertSame('other-server', $config['mcpServers']['other']['command'] ?? NULL, 'Another server was dropped from .mcp.json.');
    $this->assertArrayHasKey('drupal', $config['mcpServers']);

    file_put_contents($this->project . '/.mcp.json', '{ not json');
    [$code, $said] = $this->runSetup();
    $this->assertSame(0, $code);
    $this->assertSame('{ not json', file_get_contents($this->project . '/.mcp.json'), 'A file it could not read was overwritten.');
    $this->assertStringContainsString('mcp-tools:serve', $said, 'It did not print the config in its place.');
  }

  /**
   * Every bundle leaves out the submodules that change how calls behave.
   */
  public function testNoBundleChangesHowCallsBehave(): void {
    $moduleList = \Drupal::service('extension.list.module');
    $own = SetupCommand::ownSubmodulesOf($moduleList->getPath('mcp_tools'), array_map(fn($e) => $e->getPath(), $moduleList->getList()));
    foreach (['site-building', 'operations', 'all'] as $bundle) {
      $list = SetupCommand::setupBundle($bundle, $own);
      $this->assertNotEmpty($list);
      foreach (['mcp_tools_approval', 'mcp_tools_workspaces', 'mcp_tools_policy', 'mcp_tools_oauth', 'mcp_tools_mcp_server', 'mcp_tools_observability', 'mcp_tools_ai', 'mcp_tools_remote', 'mcp_tools_stdio'] as $module) {
        $this->assertNotContains($module, $list, "The $bundle bundle turns on $module.");
      }
    }
    $all = SetupCommand::setupBundle('all', $own);
    $this->assertContains('mcp_tools_webform', $all);
    // This environment sees test modules (extension_discovery_scan_tests).
    $this->assertSame([], array_values(array_filter($all, fn(string $m): bool => str_ends_with($m, '_test'))), 'The all bundle takes test modules.');
  }

  /**
   * Only this module's own submodules are in a bundle.
   */
  public function testOwnSubmodulesLeaveOutTestsAndOtherProjects(): void {
    $base = 'modules/contrib/mcp_tools';
    $own = SetupCommand::ownSubmodulesOf($base, [
      'mcp_tools_content' => "$base/modules/mcp_tools_content",
      'mcp_tools_queue_test' => "$base/modules/mcp_tools_batch/tests/modules/mcp_tools_queue_test",
      'mcp_tools_write_detector_test' => "$base/tests/modules/mcp_tools_write_detector_test",
      'mcp_tools_extra' => 'modules/contrib/someone_else/mcp_tools_extra',
      'mcp_tools_contentish' => 'modules/contrib/mcp_tools_contentish',
    ]);
    $this->assertSame(['mcp_tools_content'], $own);
  }

  /**
   * A site set stricter than a build needs stays as it is.
   */
  public function testAStricterSiteStaysStrict(): void {
    \Drupal::configFactory()->getEditable('mcp_tools.settings')
      ->set('access.read_only_mode', TRUE)
      ->set('access.config_only_mode', TRUE)
      ->set('access.allowed_scopes', ['read'])
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 10)
      ->set('rate_limiting.max_writes_per_hour', 100)
      ->save();
    [$code, $said] = $this->runSetup();
    $this->assertSame(0, $code, $said);
    $settings = \Drupal::config('mcp_tools.settings');
    $this->assertTrue((bool) $settings->get('access.read_only_mode'), 'Setup turned read-only mode off.');
    $this->assertTrue((bool) $settings->get('access.config_only_mode'), 'Setup turned config-only mode off.');
    $this->assertSame(['read'], $settings->get('access.allowed_scopes'), 'Setup allowed the write scope.');
    $this->assertSame(10, (int) $settings->get('rate_limiting.max_writes_per_minute'), 'Setup raised a limit the site had.');
    $this->assertSame(100, (int) $settings->get('rate_limiting.max_writes_per_hour'), 'Setup raised a limit the site had.');
    $this->assertStringContainsString('stricter', $said, 'It did not say it left the site as it is.');
  }

  /**
   * A run again keeps the user and the other modules' tools; {} stays {}.
   */
  public function testARunAgainKeepsWhatAnEarlierOneChose(): void {
    file_put_contents($this->project . '/.mcp.json', '{"mcpServers": {"other": {"command": "other-server", "args": [], "env": {}}}}');
    [$code, $said] = $this->runSetup(['other-modules' => 'foreign_tool_test', 'uid' => '5']);
    $this->assertSame(0, $code, $said);
    [$code, $said] = $this->runSetup(['bundle' => 'operations', 'uid' => '']);
    $this->assertSame(0, $code, $said);
    $raw = (string) file_get_contents($this->project . '/.mcp.json');
    $args = json_decode($raw, TRUE)['mcpServers']['drupal']['args'];
    $this->assertContains('--all-tools', $args, 'A run again dropped the other modules\' tools.');
    $this->assertContains('--uid=5', $args, 'A run again put the user back to 1.');
    $this->assertMatchesRegularExpression('/"env": \{\}/', $raw, 'Another server\'s empty object became [].');
  }

  /**
   * --uid=0 is anonymous, not the superuser.
   */
  public function testUidZeroStaysZero(): void {
    [$code, $said] = $this->runSetup(['uid' => '0']);
    $this->assertSame(0, $code, $said);
    $args = json_decode((string) file_get_contents($this->project . '/.mcp.json'), TRUE)['mcpServers']['drupal']['args'];
    $this->assertContains('--uid=0', $args);
    $this->assertNotContains('--uid=1', $args);
  }

  /**
   * A drupal entry already there is the user's: kept whole, only added to.
   */
  public function testAnEntryAlreadyThereIsKept(): void {
    $entry = [
      'command' => 'vendor/bin/drush',
      'args' => ['mcp-tools:serve', '--quiet', '--scope=read', '--server=narrow'],
      'env' => ['DRUSH_OPTIONS_URI' => 'https://example.com'],
    ];
    file_put_contents($this->project . '/.mcp.json', substr(json_encode(['mcpServers' => ['drupal' => $entry]]), 0, -1) . ', "other": 1.0, "name": "Café"}');
    [$code, $said] = $this->runSetup(['other-modules' => 'foreign_tool_test']);
    $this->assertSame(0, $code, $said);
    $raw = (string) file_get_contents($this->project . '/.mcp.json');
    $kept = json_decode($raw, TRUE)['mcpServers']['drupal'];
    $this->assertSame(array_merge($entry['args'], ['--all-tools']), $kept['args'], 'A run again changed the entry beyond adding the other modules\' tools.');
    $this->assertSame($entry['env'], $kept['env'], 'The entry\'s environment was dropped.');
    $this->assertSame('vendor/bin/drush', $kept['command']);
    $this->assertStringContainsString('"other": 1.0', $raw, 'A number in the file changed.');
    $this->assertStringContainsString('"name": "Café"', $raw, 'Text in the file was escaped.');
    $this->assertStringContainsString('Kept the drupal entry', $said);

    // An explicit --uid is set, in either form, and only once.
    [$code] = $this->runSetup(['uid' => '7']);
    $this->assertSame(0, $code);
    $args = json_decode((string) file_get_contents($this->project . '/.mcp.json'), TRUE)['mcpServers']['drupal']['args'];
    $this->assertSame(['--uid=7'], array_values(array_filter($args, fn($a) => str_starts_with($a, '--uid'))));
    $this->assertSame(['drush', '--scope=read', '--uid=7'], SetupCommand::withUid(['drush', '--uid', '5', '--scope=read', '--uid=3'], '7'));
  }

  /**
   * The index that adds to a stored list, also after a delete left a gap.
   */
  public function testNextIndex(): void {
    $this->assertSame(0, SetupCommand::nextIndex([]));
    $this->assertSame(2, SetupCommand::nextIndex(['a', 'b']));
    $this->assertSame(2, SetupCommand::nextIndex([1 => 'b']), 'The index would replace an entry.');
  }

  /**
   * A relative --path is from where drush was run, not the web root.
   */
  public function testARelativePath(): void {
    $this->assertSame('/project/sub', SetupCommand::folderFrom('sub', '/project', '/project'));
    $this->assertSame('/elsewhere/sub', SetupCommand::folderFrom('sub', '/project', '/elsewhere/'));
    $this->assertSame('/abs', SetupCommand::folderFrom('/abs', '/project', '/elsewhere'));
    $this->assertSame('/project', SetupCommand::folderFrom('', '/project', '/elsewhere'));
    $this->assertSame('C:\\x', SetupCommand::folderFrom('C:\\x', '/project', '/elsewhere'));
    $this->assertSame('\\\\srv\\share', SetupCommand::folderFrom('\\\\srv\\share', '/project', '/elsewhere'));
  }

  /**
   * A config it could not write is an error; an odd mcpServers is left alone.
   */
  public function testAFailedWriteFails(): void {
    [$code, $said] = $this->runSetup(['path' => $this->project . '/no-such-folder']);
    $this->assertNotSame(0, $code, 'A missing folder for .mcp.json passed.');
    $this->assertStringContainsString('no-such-folder', $said);
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('mcp_tools_stdio'), 'It changed the site before it refused.');

    // A .mcp.json that is a folder: refused before anything changes.
    mkdir($this->project . '/.mcp.json');
    [$code, $said] = $this->runSetup();
    rmdir($this->project . '/.mcp.json');
    $this->assertNotSame(0, $code, 'A folder named .mcp.json passed.');
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('mcp_tools_stdio'), 'It changed the site before it refused.');

    file_put_contents($this->project . '/.mcp.json', '{"mcpServers": "x"}');
    [$code, $said] = $this->runSetup();
    $this->assertSame(0, $code, $said);
    $this->assertSame('{"mcpServers": "x"}', file_get_contents($this->project . '/.mcp.json'), 'A file it could not read was overwritten.');
    $this->assertStringContainsString('mcp-tools:serve', $said, 'It did not print the config in its place.');
  }

  /**
   * A project's name stands for its submodules that have tools.
   */
  public function testAProjectNameStandsForItsSubmodules(): void {
    $providers = ['tool_belt_content', 'tool_belt_entity', 'droost', 'droost_build', 'tool_beltway'];
    [$modules, $unknown] = SetupCommand::otherModulesOf(['tool_belt', 'droost', 'canvas_tools'], $providers);
    $this->assertSame(['tool_belt_content', 'tool_belt_entity', 'droost', 'droost_build'], $modules, 'A project name took the wrong modules.');
    $this->assertSame(['canvas_tools'], $unknown);
  }

}
