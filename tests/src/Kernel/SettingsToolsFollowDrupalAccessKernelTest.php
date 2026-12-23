<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\node\Entity\NodeType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The theme, cache, cron, config, recipe and template tools ask Drupal.
 *
 * They asked the connection's scope and the tool permission only. Each
 * write now asks what the page doing the same on the site asks:
 * "administer themes", "administer site configuration", "export
 * configuration", "administer modules" for a recipe, and the create access
 * of each kind a template makes.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class SettingsToolsFollowDrupalAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'field_ui', 'filter', 'text', 'node', 'taxonomy', 'views', 'automated_cron', 'config', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_theme', 'mcp_tools_cache', 'mcp_tools_cron', 'mcp_tools_config', 'mcp_tools_recipes',
    'mcp_tools_templates',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'views', 'automated_cron', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    // User 1 is neither of the users below.
    $this->createUser();
  }

  /**
   * The writes: [name => call].
   *
   * @return array<string, callable>
   *   The writes.
   */
  private function writes(): array {
    // The live container in each call: installing a theme rebuilds it.
    $theme = $this->container->get('extension.list.theme')->exists('claro') ? 'claro' : 'default_admin';
    return [
      'install a theme' => fn() => $this->container->get('mcp_tools_theme.theme')->enableTheme($theme),
      // The theme just installed: the refused user's call leaves stark.
      'make a theme the default' => fn() => $this->container->get('mcp_tools_theme.theme')->setDefaultTheme($theme),
      'clear the caches' => fn() => $this->container->get('mcp_tools_cache.cache_service')->clearAllCaches(),
      'change the cron interval' => fn() => $this->container->get('mcp_tools_cron.cron_service')->updateSettings(10800),
      'reset the cron key' => fn() => $this->container->get('mcp_tools_cron.cron_service')->resetCronKey(),
      'apply a template' => fn() => $this->container->get('mcp_tools_templates.template')->applyTemplate('blog', ['components' => ['vocabularies']]),
    ];
  }

  /**
   * Without Drupal's permission each write is refused, and nothing changes.
   */
  public function testWithoutDrupalsPermissionNothingChanges(): void {
    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $key = $this->container->get('state')->get('system.cron_key');
    $interval = $this->config('automated_cron.settings')->get('interval');
    $calls = $this->writes() + [
      'export the configuration' => fn() => $this->container->get('mcp_tools_config.config_management')->exportConfig(),
      'compare the configuration' => fn() => $this->container->get('mcp_tools_config.config_management')->getConfigChanges(),
      'write a recipe' => fn() => $this->container->get('mcp_tools_recipes.recipes')->createRecipe('taken', 'Taken'),
    ];
    foreach ($calls as $what => $call) {
      // The scopes are the session's, and a rebuilt container drops them.
      $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A user without Drupal's permission could $what: " . json_encode($result));
    }
    $theme = $this->container->get('extension.list.theme')->exists('claro') ? 'claro' : 'default_admin';
    $this->assertNull($this->config('core.extension')->get("theme.$theme"), 'A refused call installed a theme.');
    $this->assertSame($key, $this->container->get('state')->get('system.cron_key'));
    $this->assertSame($interval, $this->config('automated_cron.settings')->get('interval'));
    $this->assertSame([], Vocabulary::loadMultiple(), 'A refused template made a vocabulary.');
    $this->assertSame('stark', $this->config('system.theme')->get('default'), 'A refused call changed the default theme.');
  }

  /**
   * The export overwrites the sync directory: "import configuration", as
   * core asks to write there. "export configuration" is a download.
   */
  public function testTheExportNeedsImportConfiguration(): void {
    $export = fn() => $this->container->get('mcp_tools_config.config_management')->exportConfig();
    $this->setCurrentUser($this->createUser(['access content', 'export configuration']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->assertSame('ACCESS_DENIED', $export()['code'] ?? NULL, 'The sync directory was overwritten with "export configuration" alone.');
    $this->setCurrentUser($this->createUser(['access content', 'import configuration']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $export();
    $this->assertTrue($done['success'], json_encode($done));
  }

  /**
   * A template's content types come with fields: "administer node fields"
   * too, not only the create access of the types.
   */
  public function testATemplatesContentTypesNeedFieldAccess(): void {
    $this->setCurrentUser($this->createUser(['access content', 'administer content types', 'administer taxonomy']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $result = $this->container->get('mcp_tools_templates.template')->applyTemplate('blog', ['components' => ['content_types']]);
    $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, json_encode($result));
    $this->assertStringContainsString('administer node fields', $result['error']);
    $this->assertSame([], NodeType::loadMultiple());
  }

  /**
   * With Drupal's permissions the same writes go through.
   */
  public function testWithDrupalsPermissionsTheWritesGoThrough(): void {
    $this->setCurrentUser($this->createUser(['access content', 'administer themes', 'administer site configuration', 'administer taxonomy']));
    $theme = $this->container->get('extension.list.theme')->exists('claro') ? 'claro' : 'default_admin';
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    foreach ($this->writes() as $what => $call) {
      // The scopes are the session's, and a rebuilt container drops them.
      $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
      $result = $call();
      $this->assertTrue($result['success'] ?? FALSE, "A user with Drupal's permission could not $what: " . json_encode($result));
    }
    $this->assertSame($theme, $this->config('system.theme')->get('default'));
  }

}
