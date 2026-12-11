<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Commands;

use Composer\Autoload\ClassLoader;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\mcp_tools\Mcp\McpToolsServerFactory;
use Drupal\mcp_tools\Mcp\Prompt\PromptRegistry;
use Drupal\mcp_tools\Mcp\Resource\ResourceRegistry;
use Drupal\mcp_tools\Mcp\Sdk;
use Drupal\mcp_tools\Mcp\ServerConfigRepository;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ClientConfigGenerator;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\mcp_tools\Service\RateLimiter;
use Drupal\mcp_tools\Tool\ToolChecker;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolManager;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * MCP Tools Drush commands.
 */
class McpToolsCommands extends DrushCommands {

  public function __construct(
    protected AccessManager $accessManager,
    protected RateLimiter $rateLimiter,
    protected ModuleHandlerInterface $moduleHandler,
    protected ConfigFactoryInterface $configFactory,
    protected ServerConfigRepository $serverConfigRepository,
    protected ResourceRegistry $resourceRegistry,
    protected PromptRegistry $promptRegistry,
    protected ToolManager $toolManager,
    protected ModuleInstallerInterface $moduleInstaller,
    protected ModuleExtensionList $moduleList,
    protected string $appRoot = '',
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('mcp_tools.access_manager'),
      $container->get('mcp_tools.rate_limiter'),
      $container->get('module_handler'),
      $container->get('config.factory'),
      $container->get('mcp_tools.server_config_repository'),
      $container->get('mcp_tools.resource_registry'),
      $container->get('mcp_tools.prompt_registry'),
      $container->get('plugin.manager.tool'),
      $container->get('module_installer'),
      $container->get('extension.list.module'),
      (string) $container->getParameter('app.root'),
    );
  }

  /**
   * Show MCP Tools status and configuration.
   */
  #[CLI\Command(name: 'mcp:status', aliases: ['mcp-status'])]
  #[CLI\Usage(name: 'drush mcp:status', description: 'Show MCP Tools configuration status')]
  public function status(): void {
    $this->io()->title('MCP Tools Status');

    // Access Status.
    $this->io()->section('Access Control');
    $this->io()->definitionList(
      ['Read-only mode' => $this->accessManager->isReadOnlyMode() ? 'ENABLED' : 'Disabled'],
      ['Config-only mode' => $this->accessManager->isConfigOnlyMode() ? 'ENABLED' : 'Disabled'],
      ['Current scopes' => implode(', ', $this->accessManager->getCurrentScopes())],
      ['Can read' => $this->accessManager->canRead() ? 'Yes' : 'No'],
      ['Can write' => $this->accessManager->canWrite() ? 'Yes' : 'No'],
      ['Can admin' => $this->accessManager->canAdmin() ? 'Yes' : 'No'],
    );

    // Rate Limiting Status.
    $this->io()->section('Rate Limiting');
    $rateStatus = $this->rateLimiter->getStatus();

    if (!$rateStatus['enabled']) {
      $this->io()->text('Rate limiting is <comment>DISABLED</comment>');
    }
    else {
      $this->io()->text('Rate limiting is <info>ENABLED</info>');
      $this->io()->definitionList(
        ['Writes/minute limit' => $rateStatus['limits']['writes_per_minute']],
        ['Writes/hour limit' => $rateStatus['limits']['writes_per_hour']],
        ['Deletes/hour limit' => $rateStatus['limits']['deletes_per_hour']],
        ['Structure changes/hour limit' => $rateStatus['limits']['structure_changes_per_hour']],
      );
    }

    // Enabled Submodules - grouped by category.
    $this->io()->section('Enabled Submodules');

    // Core-only submodules (no contrib dependencies).
    $coreSubmodules = [
      'mcp_tools_content' => 'Content CRUD',
      'mcp_tools_structure' => 'Content types, fields, roles, taxonomy',
      'mcp_tools_users' => 'User management',
      'mcp_tools_menus' => 'Menu management',
      'mcp_tools_views' => 'Views management',
      'mcp_tools_blocks' => 'Block placement',
      'mcp_tools_media' => 'Media management',
      'mcp_tools_theme' => 'Theme settings',
      'mcp_tools_layout_builder' => 'Layout Builder',
      'mcp_tools_recipes' => 'Drupal Recipes',
      'mcp_tools_config' => 'Configuration management',
      'mcp_tools_cache' => 'Cache management',
      'mcp_tools_cron' => 'Cron management',
      'mcp_tools_batch' => 'Batch operations',
      'mcp_tools_templates' => 'Site templates',
      'mcp_tools_migration' => 'Content migration',
      'mcp_tools_analysis' => 'Site analysis',
      'mcp_tools_moderation' => 'Content moderation',
      'mcp_tools_image_styles' => 'Image styles',
      'mcp_tools_jsonapi' => 'Generic entity CRUD via JSON:API',
    ];

    // Contrib-dependent submodules.
    $contribSubmodules = [
      'mcp_tools_webform' => 'Webform (requires webform)',
      'mcp_tools_paragraphs' => 'Paragraphs (requires paragraphs)',
      'mcp_tools_redirect' => 'Redirects (requires redirect)',
      'mcp_tools_pathauto' => 'Path auto (requires pathauto)',
      'mcp_tools_metatag' => 'Metatag (requires metatag)',
      'mcp_tools_scheduler' => 'Scheduler (requires scheduler)',
      'mcp_tools_search_api' => 'Search API (requires search_api)',
      'mcp_tools_sitemap' => 'Sitemap (requires simple_sitemap)',
      'mcp_tools_entity_clone' => 'Entity clone (requires entity_clone)',
      'mcp_tools_ultimate_cron' => 'Ultimate Cron (requires ultimate_cron)',
      'mcp_tools_field_group' => 'Field groups (requires field_group)',
    ];

    // Infrastructure submodules.
    $infraSubmodules = [
      'mcp_tools_stdio' => 'STDIO transport',
      'mcp_tools_remote' => 'HTTP transport',
      'mcp_tools_observability' => 'Event logging',
      'mcp_tools_mcp_server' => 'MCP Server bridge (requires mcp_server)',
    ];

    $rows = [];
    $enabledCore = 0;
    $enabledContrib = 0;
    $enabledInfra = 0;

    $this->io()->text('<info>Core-only submodules:</info>');
    foreach ($coreSubmodules as $module => $description) {
      $enabled = $this->moduleHandler->moduleExists($module);
      if ($enabled) {
        $enabledCore++;
      }
      $rows[] = [$module, $enabled ? '<info>✓</info>' : '<comment>✗</comment>', $description];
    }
    $this->io()->table(['Module', '', 'Description'], $rows);

    $rows = [];
    $this->io()->text('<info>Contrib-dependent submodules:</info>');
    foreach ($contribSubmodules as $module => $description) {
      $enabled = $this->moduleHandler->moduleExists($module);
      if ($enabled) {
        $enabledContrib++;
      }
      $rows[] = [$module, $enabled ? '<info>✓</info>' : '<comment>✗</comment>', $description];
    }
    $this->io()->table(['Module', '', 'Description'], $rows);

    $rows = [];
    $this->io()->text('<info>Infrastructure submodules:</info>');
    foreach ($infraSubmodules as $module => $description) {
      $enabled = $this->moduleHandler->moduleExists($module);
      if ($enabled) {
        $enabledInfra++;
      }
      $rows[] = [$module, $enabled ? '<info>✓</info>' : '<comment>✗</comment>', $description];
    }
    $this->io()->table(['Module', '', 'Description'], $rows);

    // Get actual tool count from tool manager.
    $toolCount = $this->countMcpTools();
    $totalSubmodules = count($coreSubmodules) + count($contribSubmodules) + count($infraSubmodules);
    $enabledCount = $enabledCore + $enabledContrib + $enabledInfra;

    $this->io()->text("Enabled: $enabledCount/$totalSubmodules submodules, $toolCount MCP tools available");

    // Security Warnings.
    $this->io()->section('Security Recommendations');
    $warnings = [];

    if (!$this->accessManager->isReadOnlyMode() && !$this->accessManager->isConfigOnlyMode()) {
      $warnings[] = '<comment>⚠</comment> Read-only mode is disabled. Enable read-only or config-only for production.';
    }

    if (!$rateStatus['enabled']) {
      $warnings[] = '<comment>⚠</comment> Rate limiting is disabled. Enable for production.';
    }

    $scopes = $this->accessManager->getCurrentScopes();
    if (in_array('write', $scopes) || in_array('admin', $scopes)) {
      $warnings[] = '<comment>⚠</comment> Write/admin scopes active. Use read-only for production.';
    }

    if (empty($warnings)) {
      $this->io()->success('All security recommendations met.');
    }
    else {
      foreach ($warnings as $warning) {
        $this->io()->text($warning);
      }
    }
  }

  /**
   * List all available MCP tools.
   */
  #[CLI\Command(name: 'mcp:tools', aliases: ['mcp-tools'])]
  #[CLI\Usage(name: 'drush mcp:tools', description: 'List all available MCP tools')]
  #[CLI\Option(name: 'format', description: 'Output format (table, json)')]
  public function tools(array $options = ['format' => 'table']): void {
    $tools = [];

    // Get all tool plugins.
    if ($this->moduleHandler->moduleExists('tool')) {
      $definitions = $this->toolManager->getDefinitions();

      foreach ($definitions as $id => $definition) {
        if (!$definition instanceof ToolDefinition) {
          continue;
        }

        // Filter to MCP tools only.
        $provider = $definition->getProvider() ?? '';
        if (is_string($provider) && str_starts_with($provider, 'mcp_tools')) {
          $tools[] = [
            'id' => $id,
            'label' => (string) $definition->getLabel(),
            'provider' => $provider,
          ];
        }
      }
    }

    if ($options['format'] === 'json') {
      $this->io()->text(json_encode($tools, JSON_PRETTY_PRINT));
      return;
    }

    $this->io()->title('Available MCP Tools');

    if (empty($tools)) {
      $this->io()->warning('No MCP tools found. Make sure tool module is enabled.');
      return;
    }

    $rows = array_map(fn($t) => [$t['id'], $t['label'], $t['provider']], $tools);
    $this->io()->table(['Tool ID', 'Label', 'Provider'], $rows);
    $this->io()->text('Total: ' . count($tools) . ' tools');
  }

  /**
   * List configured MCP server profiles.
   */
  #[CLI\Command(name: 'mcp:servers', aliases: ['mcp-servers'])]
  #[CLI\Usage(name: 'drush mcp:servers', description: 'List configured MCP server profiles')]
  #[CLI\Option(name: 'format', description: 'Output format (table, json)')]
  public function servers(array $options = ['format' => 'table']): void {
    $servers = $this->serverConfigRepository->getServers();

    if (empty($servers)) {
      $this->io()->warning('No MCP server profiles found.');
      return;
    }

    $defaultId = $this->serverConfigRepository->getDefaultServerId($servers);

    if ($options['format'] === 'json') {
      $this->io()->text(json_encode([
        'default_server' => $defaultId,
        'servers' => $servers,
      ], JSON_PRETTY_PRINT));
      return;
    }

    $rows = [];
    foreach ($servers as $id => $server) {
      $rows[] = [
        $id,
        $server['name'] ?? 'Unknown',
        $id === $defaultId ? 'yes' : '',
        !empty($server['scopes']) ? implode(', ', (array) $server['scopes']) : '-',
        !empty($server['gateway_mode']) ? 'gateway' : 'full',
        !empty($server['include_all_tools']) ? 'all' : 'mcp_tools',
        !empty($server['enable_resources']) ? 'yes' : 'no',
        !empty($server['enable_prompts']) ? 'yes' : 'no',
      ];
    }

    $this->io()->title('MCP Server Profiles');
    $this->io()->table(['ID', 'Name', 'Default', 'Scopes', 'Mode', 'Tools', 'Resources', 'Prompts'], $rows);
  }

  /**
   * Show details for a single MCP server profile.
   */
  #[CLI\Command(name: 'mcp:server-info', aliases: ['mcp-server'])]
  #[CLI\Usage(name: 'drush mcp:server-info --server=default', description: 'Show details for a server profile')]
  #[CLI\Option(name: 'server', description: 'Server profile ID')]
  #[CLI\Option(name: 'format', description: 'Output format (table, json)')]
  #[CLI\Option(name: 'tools', description: 'List tool names for this server')]
  #[CLI\Option(name: 'resources', description: 'List resources for this server')]
  #[CLI\Option(name: 'prompts', description: 'List prompts for this server')]
  public function serverInfo(
    array $options = [
      'server' => NULL,
      'format' => 'table',
      'tools' => FALSE,
      'resources' => FALSE,
      'prompts' => FALSE,
    ],
  ): void {
    $serverId = isset($options['server']) && is_string($options['server']) ? trim($options['server']) : NULL;
    $server = $this->serverConfigRepository->getServer($serverId);

    if (!$server) {
      $this->io()->error('Unknown MCP server profile' . ($serverId ? ": {$serverId}" : '') . '.');
      return;
    }

    $allowedTools = $this->getAllowedTools((bool) ($server['include_all_tools'] ?? FALSE));
    $toolNames = array_map(
      static fn(string $id): string => McpToolsServerFactory::pluginIdToMcpName($id),
      array_keys($allowedTools),
    );
    sort($toolNames);

    // Which other modules' tools: those ticked on the settings page, every
    // module's while none was chosen, none without include_all_tools.
    $chosen = OtherModules::chosen();
    $otherModules = empty($server['include_all_tools']) ? [] : ($chosen ?? 'all');

    $resourceCount = 0;
    $resourceTemplates = 0;
    if (!empty($server['enable_resources'])) {
      $resources = $this->resourceRegistry->getResources();
      $templates = $this->resourceRegistry->getResourceTemplates();
      $resourceCount = count($this->dedupeListByKey($resources, 'uri'));
      $resourceTemplates = count($this->dedupeListByKey($templates, 'uriTemplate'));
    }

    $promptCount = 0;
    if (!empty($server['enable_prompts'])) {
      $prompts = $this->promptRegistry->getPrompts();
      $promptCount = count($this->dedupeListByKey($prompts, 'name'));
    }

    $availableToolCount = count($allowedTools);
    $exposedToolCount = !empty($server['gateway_mode']) ? 3 : $availableToolCount;

    if ($options['format'] === 'json') {
      $payload = [
        'id' => $server['id'] ?? $serverId,
        'name' => $server['name'] ?? 'Drupal MCP Tools',
        'version' => $server['version'] ?? '1.0.0',
        'pagination_limit' => $server['pagination_limit'] ?? 50,
        'scopes' => $server['scopes'] ?? [],
        'gateway_mode' => (bool) ($server['gateway_mode'] ?? FALSE),
        'include_all_tools' => (bool) ($server['include_all_tools'] ?? FALSE),
        'other_modules' => $otherModules,
        'enable_resources' => (bool) ($server['enable_resources'] ?? TRUE),
        'enable_prompts' => (bool) ($server['enable_prompts'] ?? TRUE),
        'transports' => $server['transports'] ?? [],
        'counts' => [
          'available_tools' => $availableToolCount,
          'exposed_tools' => $exposedToolCount,
          'resources' => $resourceCount,
          'resource_templates' => $resourceTemplates,
          'prompts' => $promptCount,
        ],
      ];

      if (!empty($options['tools'])) {
        $payload['tools'] = $toolNames;
      }
      if (!empty($options['resources'])) {
        $payload['resources'] = !empty($server['enable_resources'])
          ? array_values(array_column($this->resourceRegistry->getResources(), 'uri'))
          : [];
        $payload['resource_templates'] = !empty($server['enable_resources'])
          ? array_values(array_column($this->resourceRegistry->getResourceTemplates(), 'uriTemplate'))
          : [];
      }
      if (!empty($options['prompts'])) {
        $payload['prompts'] = !empty($server['enable_prompts'])
          ? array_values(array_column($this->promptRegistry->getPrompts(), 'name'))
          : [];
      }

      $this->io()->text(json_encode($payload, JSON_PRETTY_PRINT));
      return;
    }

    $this->io()->title('MCP Server Profile: ' . ($server['id'] ?? $serverId));
    $this->io()->definitionList(
      ['Name' => $server['name'] ?? 'Drupal MCP Tools'],
      ['Version' => $server['version'] ?? '1.0.0'],
      ['Scopes' => !empty($server['scopes']) ? implode(', ', (array) $server['scopes']) : '-'],
      ['Gateway mode' => !empty($server['gateway_mode']) ? 'Enabled' : 'Disabled'],
      ['Include all tools' => !empty($server['include_all_tools']) ? 'Yes' : 'No'],
      ['Other modules offered' => $otherModules === 'all' ? 'every module (none chosen on the settings page)' : ($otherModules === [] ? 'none' : implode(', ', $otherModules))],
      ['Resources enabled' => !empty($server['enable_resources']) ? 'Yes' : 'No'],
      ['Prompts enabled' => !empty($server['enable_prompts']) ? 'Yes' : 'No'],
      ['Transports' => !empty($server['transports']) ? implode(', ', (array) $server['transports']) : 'all'],
      ['Pagination limit' => (string) ($server['pagination_limit'] ?? 50)],
    );

    $this->io()->section('Component Counts');
    $this->io()->definitionList(
      ['Available tools' => (string) $availableToolCount],
      ['Exposed tools' => (string) $exposedToolCount],
      ['Resources' => (string) $resourceCount],
      ['Resource templates' => (string) $resourceTemplates],
      ['Prompts' => (string) $promptCount],
    );

    if (!empty($options['tools'])) {
      $this->io()->section('Tools');
      $this->io()->listing($toolNames ?: ['(none)']);
    }

    if (!empty($options['resources'])) {
      $resources = !empty($server['enable_resources'])
        ? array_values(array_column($this->dedupeListByKey($this->resourceRegistry->getResources(), 'uri'), 'uri'))
        : [];
      $templates = !empty($server['enable_resources'])
        ? array_values(array_column($this->dedupeListByKey($this->resourceRegistry->getResourceTemplates(), 'uriTemplate'), 'uriTemplate'))
        : [];
      $this->io()->section('Resources');
      $this->io()->listing($resources ?: ['(none)']);
      $this->io()->section('Resource Templates');
      $this->io()->listing($templates ?: ['(none)']);
    }

    if (!empty($options['prompts'])) {
      $prompts = !empty($server['enable_prompts'])
        ? array_values(array_column($this->dedupeListByKey($this->promptRegistry->getPrompts(), 'name'), 'name'))
        : [];
      $this->io()->section('Prompts');
      $this->io()->listing($prompts ?: ['(none)']);
    }
  }

  /**
   * Smoke-test server configuration and dependencies.
   */
  #[CLI\Command(name: 'mcp:server-smoke', aliases: ['mcp-smoke'])]
  #[CLI\Usage(name: 'drush mcp:server-smoke --server=default', description: 'Smoke-test server config and dependencies')]
  #[CLI\Option(name: 'server', description: 'Server profile ID')]
  public function serverSmoke(array $options = ['server' => NULL]): void {
    $serverId = isset($options['server']) && is_string($options['server']) ? trim($options['server']) : NULL;
    $server = $this->serverConfigRepository->getServer($serverId);

    if (!$server) {
      $this->io()->error('Unknown MCP server profile' . ($serverId ? ": {$serverId}" : '') . '.');
      return;
    }

    $issues = [];

    if (Sdk::serverClass() === NULL) {
      $issues[] = 'Missing dependency: mcp/sdk (' . Sdk::INSTALL_COMMAND . ').';
    }

    if (!$this->moduleHandler->moduleExists('tool')) {
      $issues[] = 'Drupal Tool API module is not enabled.';
    }

    $access = $this->serverConfigRepository->checkAccess($server, NULL);
    if (!$access['allowed']) {
      $issues[] = $access['message'] ?? 'Access denied by server permission callback.';
    }

    $allowedTools = $this->getAllowedTools((bool) ($server['include_all_tools'] ?? FALSE));
    if (empty($allowedTools)) {
      $issues[] = 'No Tool API tools are available for this server profile.';
    }

    if (!empty($server['enable_resources'])) {
      $resources = $this->resourceRegistry->getResources();
      $templates = $this->resourceRegistry->getResourceTemplates();
      $resourceCount = count($this->dedupeListByKey($resources, 'uri'));
      $resourceTemplates = count($this->dedupeListByKey($templates, 'uriTemplate'));
      if ($resourceCount === 0 && $resourceTemplates === 0) {
        $issues[] = 'Resources are enabled but none are registered.';
      }
    }

    if (!empty($server['enable_prompts'])) {
      $prompts = $this->promptRegistry->getPrompts();
      if (count($this->dedupeListByKey($prompts, 'name')) === 0) {
        $issues[] = 'Prompts are enabled but none are registered.';
      }
    }

    if (!empty($issues)) {
      $this->io()->warning('Smoke test detected issues:');
      $this->io()->listing($issues);
      return;
    }

    $this->io()->success('Smoke test passed.');
  }

  /**
   * Reset rate limits for the current client.
   */
  #[CLI\Command(name: 'mcp:reset-limits', aliases: ['mcp-reset'])]
  #[CLI\Usage(name: 'drush mcp:reset-limits', description: 'Reset rate limits for current client')]
  public function resetLimits(): void {
    $this->rateLimiter->resetLimits();
    $this->io()->success('Rate limits reset for current client.');
  }

  /**
   * What a model needs that a module's Tool API tools lack.
   *
   * For any module with Tool API tools, ours or another's: it reads their
   * definitions and runs nothing. Exit code 1 when there are findings (a
   * "maybe" alone does not count).
   */
  #[CLI\Command(name: 'mcp-tools:check-tools', aliases: ['mcp-check-tools'])]
  #[CLI\Argument(name: 'prefix', description: 'The tools of the modules whose name starts with this, for example tool_belt or canvas_tools')]
  #[CLI\Option(name: 'json', description: 'Print the findings as JSON')]
  #[CLI\Usage(name: 'drush mcp-tools:check-tools tool_belt', description: "Check Tool Belt's tools")]
  #[CLI\Usage(name: 'drush mcp-tools:check-tools mcp_tools', description: "Check MCP Tools' own tools")]
  public function checkTools(string $prefix, array $options = ['json' => FALSE]): int {
    $result = (new ToolChecker($this->toolManager))->check($prefix);
    $counted = array_values(array_filter($result['findings'], static fn(array $f): bool => !str_starts_with($f['what'], 'maybe')));
    if (!empty($options['json'])) {
      $this->output()->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      // No tools for the prefix is not a pass (a typo, a module not on).
      return $counted === [] && $result['tools'] > 0 ? 0 : 1;
    }
    if ($result['tools'] === 0) {
      $this->io()->warning("No Tool API tools of a module whose name starts with '$prefix' are on this site (is the module enabled?).");
      return 1;
    }
    $this->io()->text(sprintf('%s: %d tools, %d with findings.', $prefix, $result['tools'], $result['tools_with_findings']));
    foreach ($result['findings'] as $finding) {
      $this->io()->text(sprintf('  - %s [%s] %s: %s', $finding['tool'], $finding['rule'], $finding['where'], $finding['what']));
    }
    if ($counted === []) {
      $this->io()->success($result['findings'] === [] ? 'Nothing found.' : 'Only "maybe" findings: read them, nothing failed.');
      return 0;
    }
    $this->io()->text('What each rule means: deletes-undeclared (a delete that does not declare destructive, so no client asks first), names-missing-tool (a description names a tool that is not there), shapeless-list (a list or map whose items neither schema nor text shows), bare-input (an input with no description), unlisted-choice (maybe: a choice with its values not named).');
    return 1;
  }

  /**
   * Apply development profile: enable core submodules and set development mode.
   */
  #[CLI\Command(name: 'mcp:dev-profile', aliases: ['mcp-dev'])]
  #[CLI\Usage(name: 'drush mcp:dev-profile', description: 'Apply development preset and enable recommended submodules')]
  #[CLI\Option(name: 'skip-modules', description: 'Skip enabling submodules (only apply config preset)')]
  public function devProfile(array $options = ['skip-modules' => FALSE]): void {
    $this->io()->title('MCP Tools Development Profile');

    // Apply development mode preset.
    $config = $this->configFactory->getEditable('mcp_tools.settings');
    $config->set('mode', 'development');
    $config->set('access.read_only_mode', FALSE);
    $config->set('access.config_only_mode', FALSE);
    $config->set('access.default_scopes', ['read', 'write']);
    $config->set('access.allowed_scopes', ['read', 'write', 'admin']);
    $config->set('access.audit_logging', FALSE);
    $config->set('rate_limiting.enabled', FALSE);
    $config->save();

    $this->io()->success('Applied development mode preset.');

    if (!empty($options['skip-modules'])) {
      $this->io()->text('Skipped module installation (--skip-modules).');
      return;
    }

    // Enable recommended core-only submodules for development.
    $recommendedModules = [
      'mcp_tools_content',
      'mcp_tools_structure',
      'mcp_tools_users',
      'mcp_tools_menus',
      'mcp_tools_views',
      'mcp_tools_blocks',
      'mcp_tools_media',
      'mcp_tools_theme',
      'mcp_tools_config',
      'mcp_tools_cache',
      'mcp_tools_templates',
      'mcp_tools_analysis',
      'mcp_tools_stdio',
    ];

    $toInstall = [];
    foreach ($recommendedModules as $module) {
      if (!$this->moduleHandler->moduleExists($module)) {
        // Check if module exists in the filesystem.
        $moduleInfo = $this->moduleList->getExtensionInfo($module);
        if (!empty($moduleInfo)) {
          $toInstall[] = $module;
        }
      }
    }

    if (empty($toInstall)) {
      $this->io()->text('All recommended submodules are already enabled.');
    }
    else {
      $this->io()->text('Enabling: ' . implode(', ', $toInstall));
      try {
        $this->moduleInstaller->install($toInstall);
        $this->io()->success('Enabled ' . count($toInstall) . ' submodules.');
      }
      catch (\Exception $e) {
        $this->io()->error('Failed to enable modules: ' . $e->getMessage());
        return;
      }
    }

    $toolCount = $this->countMcpTools();
    $this->io()->newLine();
    $this->io()->text("Development profile applied. $toolCount MCP tools now available.");
    $this->io()->text('');
    $this->io()->text('Next steps:');
    $this->io()->text('  1) Start STDIO server: drush mcp-tools:serve --uid=1');
    $this->io()->text('  2) Configure your MCP client (see docs/CLIENT_INTEGRATIONS.md)');
    $this->io()->text('  3) Run drush mcp:status to verify configuration');
  }

  /**
   * Generate MCP client configuration JSON for AI editors.
   */
  #[CLI\Command(name: 'mcp-tools:client-config', aliases: ['mcp-client-config'])]
  #[CLI\Usage(name: 'drush mcp-tools:client-config', description: 'Generate MCP client config JSON')]
  #[CLI\Usage(name: 'drush mcp-tools:client-config --scope=read', description: 'Generate read-only config')]
  #[CLI\Usage(name: 'drush mcp-tools:client-config > .mcp.json', description: 'Save config directly to file')]
  #[CLI\Option(name: 'scope', description: 'Scopes for the MCP server (default: read,write)')]
  #[CLI\Option(name: 'uid', description: 'Drupal user ID for tool execution (default: 1)')]
  public function clientConfig(array $options = ['scope' => 'read,write', 'uid' => '1']): void {
    $scope = is_string($options['scope']) ? $options['scope'] : 'read,write';
    $uid = is_string($options['uid']) ? $options['uid'] : '1';

    $drupalRoot = $this->appRoot;
    $isDdev = (bool) getenv('IS_DDEV_PROJECT');
    $isLando = (bool) getenv('LANDO');

    // Where Composer installed drush. On a site built from
    // drupal/recommended-project that is beside the web root, not inside it.
    $vendorDir = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2);

    $generator = new ClientConfigGenerator();
    $config = $generator->buildConfig($drupalRoot, $isDdev, $isLando, $scope, $uid, $vendorDir);

    // JSON to stdout (pipeable to file).
    $this->output()->write(json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    // Instructions to stderr (not captured when piping).
    fwrite(\STDERR, "\nSave this as one of:\n");
    fwrite(\STDERR, "  Claude Code:    .mcp.json (project root)\n");
    fwrite(\STDERR, "  Claude Desktop: ~/Library/Application Support/Claude/claude_desktop_config.json\n");
    fwrite(\STDERR, "  Cursor:         .cursor/mcp.json (project root)\n");
    fwrite(\STDERR, "  Windsurf:       .windsurf/mcp.json (project root)\n");
  }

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
   * One step from a fresh site to a connected assistant.
   *
   * Enables the transport and a bundle of tool submodules, keeps the safety
   * on (a yes before harm, the audit log), turns write limits on with room,
   * offers other modules' Tool API tools when asked, and writes the client's
   * .mcp.json (the servers already in it stay).
   */
  #[CLI\Command(name: 'mcp-tools:setup', aliases: ['mcp-setup'])]
  #[CLI\Usage(name: 'drush mcp-tools:setup', description: 'Site-building tools, safe defaults, and .mcp.json for Claude Code')]
  #[CLI\Usage(name: 'drush mcp-tools:setup --bundle=all', description: 'Every tool submodule this site can run')]
  #[CLI\Usage(name: 'drush mcp-tools:setup --other-modules=canvas_tools', description: "Also offer another module's Tool API tools")]
  #[CLI\Usage(name: 'drush mcp-tools:setup --http', description: 'Also the HTTP endpoint, for a remote site')]
  #[CLI\Option(name: 'bundle', description: 'site-building (default), operations, or all')]
  #[CLI\Option(name: 'other-modules', description: 'Comma-separated modules whose Tool API tools the server also offers')]
  #[CLI\Option(name: 'no-limits', description: 'Write limits off (local work): turns off the limits MCP Tools ships with; limits the site set itself stay')]
  #[CLI\Option(name: 'http', description: 'Also enable the HTTP endpoint (mcp_tools_remote)')]
  #[CLI\Option(name: 'print', description: 'Print the client config alone on stdout; write no file')]
  #[CLI\Option(name: 'path', description: 'The folder for .mcp.json, from where you run drush (default: the project root)')]
  #[CLI\Option(name: 'uid', description: 'The user the tools run as over STDIO (default: the one .mcp.json names, else 1)')]
  public function setup(
    array $options = [
      'bundle' => 'site-building',
      'other-modules' => '',
      'no-limits' => FALSE,
      'http' => FALSE,
      'print' => FALSE,
      'path' => '',
      'uid' => '',
    ],
  ): int {
    // With --print the config goes to stdout alone, so it can be piped into
    // a file; what was done goes to stderr.
    $io = empty($options['print']) ? $this->io() : $this->io()->getErrorStyle();
    $io->title('MCP Tools setup');
    $uidAsked = trim((string) ($options['uid'] ?? ''));
    if ($uidAsked !== '' && !ctype_digit($uidAsked)) {
      $io->error("--uid takes a user ID (a number), not '$uidAsked'.");
      return self::EXIT_FAILURE;
    }
    $own = self::ownSubmodulesOf(
      $this->moduleList->getPath('mcp_tools'),
      array_map(fn($extension): string => $extension->getPath(), $this->moduleList->getList()),
    );
    try {
      $bundle = self::setupBundle((string) ($options['bundle'] ?: 'site-building'), $own);
    }
    catch (\InvalidArgumentException $e) {
      $io->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    // Asked for before anything is changed.
    $asked = array_values(array_filter(array_map('trim', explode(',', (string) ($options['other-modules'] ?? '')))));
    $providers = OtherModules::providers($this->toolManager);
    [$others, $unknown] = self::otherModulesOf($asked, array_keys($providers));
    if ($unknown !== []) {
      $io->error(sprintf(
        'No Tool API tools of %s on this site: enable the module first. Modules here with tools: %s.',
        implode(', ', $unknown),
        implode(', ', array_keys($providers)) ?: 'none',
      ));
      return self::EXIT_FAILURE;
    }
    // Where the client config goes, also checked before anything is changed.
    $vendorDir = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2);
    $dir = $this->setupFolder((string) ($options['path'] ?? ''), dirname($vendorDir));
    $file = rtrim($dir, '/') . '/.mcp.json';
    $existing = NULL;
    $readable = TRUE;
    if (empty($options['print'])) {
      $refusal = match (TRUE) {
        !is_dir($dir) => "There is no folder $dir for .mcp.json: give --path a folder that exists, or use --print.",
        file_exists($file) && !is_file($file) => "$file is not a file: move it, or use --print.",
        is_file($file) && !is_writable($file) => "$file cannot be written: change that, or use --print.",
        !file_exists($file) && !is_writable($dir) => "$dir cannot be written: give --path another folder, or use --print.",
        default => NULL,
      };
      if ($refusal !== NULL) {
        $io->error($refusal . ' Nothing was changed.');
        return self::EXIT_FAILURE;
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
    $want = array_merge(['mcp_tools_stdio'], empty($options['http']) ? [] : ['mcp_tools_remote'], $bundle);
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
    $noLimits = !empty($options['no-limits']);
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
    if ($kept) {
      $entry = $existing->mcpServers->drupal;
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
      $entry = (new ClientConfigGenerator())->buildConfig($this->appRoot, (bool) getenv('IS_DDEV_PROJECT'), (bool) getenv('LANDO'), 'read,write', $uidAsked !== '' ? $uidAsked : '1', $vendorDir)['mcpServers']['drupal'];
      if ($offersOthers) {
        $entry['args'][] = '--all-tools';
      }
    }
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
    $json = json_encode(['mcpServers' => ['drupal' => $entry]], $flags) . "\n";
    $written = FALSE;
    $failed = '';
    if (empty($options['print'])) {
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
    if ($kept && $readable && empty($options['print'])) {
      $io->text('Kept the drupal entry already in .mcp.json, with its scope, user and options' . ($added ? '; added ' . implode(' and ', $added) : '') . '. To have setup write it new, remove that entry and run setup again.');
    }
    if ($written) {
      $io->success("Wrote $file. Open Claude Code in $dir and ask. Other clients: drush mcp-tools:client-config shows where theirs goes.");
    }
    else {
      if ($failed !== '') {
        $io->error($failed);
      }
      $this->output()->write($json);
    }
    if (!empty($options['http'])) {
      $this->configFactory->reset('mcp_tools_remote.settings');
      $next = self::nextIndex((array) ($this->configFactory->get('mcp_tools_remote.settings')->get('allowed_origins') ?? []));
      $io->text('HTTP: choose the user the tools run as and make a key at /admin/config/services/mcp-tools/remote (the page gives the line to paste), or: drush mcp-tools:remote-setup && drush mcp-tools:remote-key-create --label=Claude --scopes=read,write');
      $io->text("For any address but localhost, add its exact host name under Allowed origins on that page, or: drush config:set mcp_tools_remote.settings allowed_origins.$next example.com. Until then the endpoint refuses it with a 403 and logs the host.");
    }
    return $failed === '' ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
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
   * The folder for .mcp.json: a relative --path is from where drush ran.
   *
   * Drush changes to the web root before a command runs, so a relative path
   * is resolved against the folder drush was started in.
   */
  private function setupFolder(string $path, string $default): string {
    try {
      $cwd = (string) $this->getConfig()->cwd();
    }
    catch (\Throwable) {
      // Outside Drush (a test) there is no Drush config.
      $cwd = (string) getcwd();
    }
    return self::folderFrom($path, $default, $cwd);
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

  /**
   * Count MCP tools from the tool manager.
   *
   * @return int
   *   Number of MCP tools available.
   */
  private function countMcpTools(): int {
    $definitions = $this->toolManager->getDefinitions();
    $count = 0;

    foreach ($definitions as $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }
      $provider = $definition->getProvider() ?? '';
      if (is_string($provider) && str_starts_with($provider, 'mcp_tools')) {
        $count++;
      }
    }

    return $count;
  }

  /**
   * Returns allowed Tool API plugin definitions for a server profile.
   *
   * @return array<string,
   *   \Drupal\tool\Tool\ToolDefinition>
   */
  private function getAllowedTools(bool $includeAllTools, string $providerPrefix = 'mcp_tools'): array {
    $definitions = $this->toolManager->getDefinitions();
    $allowed = [];

    foreach ($definitions as $id => $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }
      if (!OtherModules::offered($definition, $includeAllTools, $providerPrefix)) {
        continue;
      }
      $allowed[(string) $id] = $definition;
    }

    return $allowed;
  }

  /**
   * Deduplicates component lists by key.
   *
   * @param array<int, array<string, mixed>> $items
   *   The items to deduplicate.
   * @param string $key
   *   The key to deduplicate by.
   *
   * @return array<int, array<string, mixed>>
   *   The deduplicated items.
   */
  private function dedupeListByKey(array $items, string $key): array {
    $seen = [];
    $deduped = [];

    foreach ($items as $item) {
      $value = $item[$key] ?? NULL;
      if (!is_string($value) || $value === '') {
        continue;
      }
      if (isset($seen[$value])) {
        continue;
      }
      $seen[$value] = TRUE;
      $deduped[] = $item;
    }

    return $deduped;
  }

}
