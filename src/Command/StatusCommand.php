<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\RateLimiter;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shows MCP Tools status and configuration.
 */
#[AsCommand(name: 'mcp:status', description: 'Show MCP Tools status and configuration.', aliases: ['mcp-status'])]
class StatusCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'mcp_tools.access_manager')]
    protected readonly AccessManager $accessManager,
    #[Autowire(service: 'mcp_tools.rate_limiter')]
    protected readonly RateLimiter $rateLimiter,
    #[Autowire(service: 'module_handler')]
    protected readonly ModuleHandlerInterface $moduleHandler,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setHelp(self::examples(['mcp:status' => 'Show MCP Tools configuration status']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $io->title('MCP Tools Status');

    // Access Status.
    $io->section('Access Control');
    $io->definitionList(
      ['Read-only mode' => $this->accessManager->isReadOnlyMode() ? 'ENABLED' : 'Disabled'],
      ['Config-only mode' => $this->accessManager->isConfigOnlyMode() ? 'ENABLED' : 'Disabled'],
      ['Current scopes' => implode(', ', $this->accessManager->getCurrentScopes())],
      ['Can read' => $this->accessManager->canRead() ? 'Yes' : 'No'],
      ['Can write' => $this->accessManager->canWrite() ? 'Yes' : 'No'],
      ['Can admin' => $this->accessManager->canAdmin() ? 'Yes' : 'No'],
    );

    // Rate Limiting Status.
    $io->section('Rate Limiting');
    $rateStatus = $this->rateLimiter->getStatus();

    if (!$rateStatus['enabled']) {
      $io->text('Rate limiting is <comment>DISABLED</comment>');
    }
    else {
      $io->text('Rate limiting is <info>ENABLED</info>');
      $io->definitionList(
        ['Writes/minute limit' => $rateStatus['limits']['writes_per_minute']],
        ['Writes/hour limit' => $rateStatus['limits']['writes_per_hour']],
        ['Deletes/hour limit' => $rateStatus['limits']['deletes_per_hour']],
        ['Structure changes/hour limit' => $rateStatus['limits']['structure_changes_per_hour']],
      );
    }

    // Enabled Submodules - grouped by category.
    $io->section('Enabled Submodules');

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

    $io->text('<info>Core-only submodules:</info>');
    foreach ($coreSubmodules as $module => $description) {
      $enabled = $this->moduleHandler->moduleExists($module);
      if ($enabled) {
        $enabledCore++;
      }
      $rows[] = [$module, $enabled ? '<info>✓</info>' : '<comment>✗</comment>', $description];
    }
    $io->table(['Module', '', 'Description'], $rows);

    $rows = [];
    $io->text('<info>Contrib-dependent submodules:</info>');
    foreach ($contribSubmodules as $module => $description) {
      $enabled = $this->moduleHandler->moduleExists($module);
      if ($enabled) {
        $enabledContrib++;
      }
      $rows[] = [$module, $enabled ? '<info>✓</info>' : '<comment>✗</comment>', $description];
    }
    $io->table(['Module', '', 'Description'], $rows);

    $rows = [];
    $io->text('<info>Infrastructure submodules:</info>');
    foreach ($infraSubmodules as $module => $description) {
      $enabled = $this->moduleHandler->moduleExists($module);
      if ($enabled) {
        $enabledInfra++;
      }
      $rows[] = [$module, $enabled ? '<info>✓</info>' : '<comment>✗</comment>', $description];
    }
    $io->table(['Module', '', 'Description'], $rows);

    // Get actual tool count from tool manager.
    $toolCount = count(self::mcpTools($this->toolManager));
    $totalSubmodules = count($coreSubmodules) + count($contribSubmodules) + count($infraSubmodules);
    $enabledCount = $enabledCore + $enabledContrib + $enabledInfra;

    $io->text("Enabled: $enabledCount/$totalSubmodules submodules, $toolCount MCP tools available");

    // Security Warnings.
    $io->section('Security Recommendations');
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
      $io->success('All security recommendations met.');
    }
    else {
      foreach ($warnings as $warning) {
        $io->text($warning);
      }
    }
    return self::SUCCESS;
  }

}
