<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\search_api\Entity\Index;
use Drupal\Tests\mcp_tools\Traits\NeedsContribModulesTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\ToolDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The reads of contributed modules ask those modules' own permissions.
 *
 * As ReadToolsFollowDrupalAccessKernelTest, on a site that has the module:
 * a permission's name with a mistake would lock out all but user 1.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ContribReadToolsFollowDrupalAccessKernelTest extends KernelTestBase {

  use NeedsContribModulesTrait;
  use RunsToolsTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'filter', 'text', 'file', 'node', 'path', 'path_alias', 'link', 'views', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * The submodules, the modules each needs, and how many reads it names.
   */
  public static function submodules(): array {
    return [
      'metatag' => ['mcp_tools_metatag', ['token', 'metatag'], 1],
      'pathauto' => ['mcp_tools_pathauto', ['token', 'pathauto'], 2],
      'redirect' => ['mcp_tools_redirect', ['redirect'], 3],
      'search_api' => ['mcp_tools_search_api', ['search_api'], 4],
      'sitemap' => ['mcp_tools_sitemap', ['simple_sitemap'], 4],
      'ultimate_cron' => ['mcp_tools_ultimate_cron', ['ultimate_cron'], 3],
    ];
  }

  /**
   * Each names a permission that exists, and is refused without it.
   */
  #[DataProvider('submodules')]
  public function testEachAsksItsPermission(string $submodule, array $needs, int $count): void {
    $this->enableContribModules($needs, [$submodule]);
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    $this->createUser();
    $known = $this->container->get('user.permissions')->getPermissions();
    $category = substr($submodule, strlen('mcp_tools_'));
    $this->setCurrentUser($this->createUser(["mcp_tools use $category", 'access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $named = 0;
    foreach ($this->container->get('plugin.manager.tool')->getDefinitions() as $id => $definition) {
      if (!$definition instanceof ToolDefinition || $definition->getProvider() !== $submodule || ($permissions = $definition->getClass()::drupalPermissions()) === []) {
        continue;
      }
      $named++;
      foreach ($permissions as $permission) {
        $this->assertArrayHasKey($permission, $known, "$id asks a permission that does not exist.");
      }
      $inputs = [];
      foreach ($definition->getInputDefinitions() as $name => $input) {
        if ($input->isRequired()) {
          $inputs[$name] = $input->getDataType() === 'integer' ? 1 : 'none';
        }
      }
      $result = $this->runTool($id, $inputs)->getResult();
      $this->assertFalse($result->isSuccess(), "$id answered without " . implode(' or ', $permissions));
      $this->assertStringContainsString('that needs the permission "', McpToolsToolBase::plainMessage($result->getMessage()), $id);
    }
    $this->assertSame($count, $named, 'The reads of this submodule that name a permission.');
  }

  /**
   * Who only searches gets the names of the indexes, not how they are set up.
   */
  public function testTheIndexesForWhoOnlySearches(): void {
    $this->enableContribModules(['search_api'], ['mcp_tools_search_api']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['mcp_tools', 'search_api']);
    foreach (['open' => TRUE, 'closed' => FALSE] as $id => $status) {
      // An index without a server is switched off when it is saved.
      $values = ['id' => $id, 'name' => $id, 'status' => $status, 'read_only' => FALSE, 'tracker_settings' => ['default' => []], 'datasource_settings' => []];
      $this->config("search_api.index.$id")->setData($values + ['uuid' => $this->container->get('uuid')->generate(), 'langcode' => 'en', 'dependencies' => [], 'description' => '', 'server' => 'secret_server', 'field_settings' => [], 'processor_settings' => [], 'options' => []])->save(TRUE);
    }
    $this->assertCount(2, Index::loadMultiple());
    $this->createUser();
    $list = function (array $permissions): array {
      $this->setCurrentUser($this->createUser($permissions));
      return $this->container->get('mcp_tools_search_api.search_api_service')->listIndexes()['indexes'];
    };
    $this->assertSame([['id' => 'open', 'label' => 'open', 'status' => 'enabled']], $list(['mcp_tools use search_api']));
    $managed = $list(['mcp_tools use search_api', 'administer search_api']);
    $this->assertCount(2, $managed);
    $this->assertSame('secret_server', $managed[0]['server']);
  }

}
