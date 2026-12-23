<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolManager;

/**
 * Smoke tests for MCP Tools Tool API plugins.
 *
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ToolSmokeKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    // MCP Tools (base + all core-only submodules).
    'mcp_tools',
    'mcp_tools_analysis',
    'mcp_tools_batch',
    'mcp_tools_blocks',
    'mcp_tools_cache',
    'mcp_tools_config',
    'mcp_tools_content',
    'mcp_tools_cron',
    'mcp_tools_image_styles',
    'mcp_tools_layout_builder',
    'mcp_tools_media',
    'mcp_tools_menus',
    'migrate',
    'migrate_plus',
    'mcp_tools_migration',
    'mcp_tools_moderation',
    'mcp_tools_recipes',
    'mcp_tools_structure',
    'mcp_tools_templates',
    'mcp_tools_theme',
    'mcp_tools_users',
    'mcp_tools_views',
    'mcp_tools_jsonapi',

    // Required dependencies (core + Tool API).
    'tool',
    'block',
    'content_moderation',
    'dblog',
    'field',
    'file',
    'image',
    'layout_builder',
    'layout_discovery',
    'media',
    'menu_link_content',
    'node',
    'system',
    'taxonomy',
    'update',
    'user',
    'views',
    'workflows',
    'jsonapi',
    'serialization',
  ];

  /**
   * The site status counts the modules that are installed.
   */
  public function testSiteStatusCountsInstalledModules(): void {
    $modules = $this->container->get('mcp_tools.site_health')->getSiteStatus()['modules'];
    $installed = count($this->container->get('module_handler')->getModuleList());

    $this->assertGreaterThan(20, $installed);
    $this->assertSame($installed, $modules['total_installed']);
    $this->assertGreaterThan(0, $modules['core_count'], 'Core modules such as system and node are counted.');
    $this->assertGreaterThan(0, $modules['contrib_count'], 'Contrib modules such as tool and mcp_tools are counted.');
    $this->assertSame($installed, $modules['core_count'] + $modules['contrib_count'] + $modules['custom_count']);
  }

  /**
   * Verifies all core tools can be instantiated and access() does not throw.
   */
  public function testCoreToolsInstantiateAndAccessDoesNotThrow(): void {
    $this->installConfig(['mcp_tools']);

    $toolManager = $this->container->get('plugin.manager.tool');
    $this->assertInstanceOf(ToolManager::class, $toolManager);

    $definitions = $toolManager->getDefinitions();
    $mcpDefinitions = array_filter(
      $definitions,
      static fn(mixed $definition): bool => $definition instanceof ToolDefinition && str_starts_with($definition->getProvider(), 'mcp_tools')
    );

    // Base module + core-only submodules provide 161 tools.
    // 162 with mcp_migration_rollback (beta25).
    // 163 with mcp_structure_update_term (beta33).
    // 164 with mcp_structure_set_field_display, 165 with
    // mcp_content_edit_text, 166 with mcp_content_embed_markup, 169 with
    // the three revision tools, 170 with mcp_moderation_review_queue, 171
    // with mcp_moderation_set_workflow_types (beta33).
    // 174 with mcp_config_enable_module (beta49).
    $this->assertCount(174, $mcpDefinitions);

    $account = $this->createStub(AccountInterface::class);
    $account->method('hasPermission')->willReturn(FALSE);

    foreach (array_keys($mcpDefinitions) as $toolId) {
      $tool = $toolManager->createInstance($toolId);
      $this->assertInstanceOf(McpToolsToolBase::class, $tool, $toolId);
      $this->assertIsBool($tool->access($account), $toolId);
    }
  }

}
