<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_blocks\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A view's block given without its display is answered with the full id.
 *
 * A model placed 'views_block:newest_recipes', where the block is
 * 'views_block:newest_recipes-block_1', and was only told to list the
 * blocks (framework run of 2026-11-27).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_blocks')]
final class NearViewBlockKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'views', 'block', 'path_alias', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_blocks', 'mcp_tools_views',
  ];

  /**
   * The block meant is named in the refusal.
   */
  public function testAViewBlockWithoutItsDisplayIsNamed(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    NodeType::create(['type' => 'recipe', 'name' => 'Recipe'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $made = $this->container->get('mcp_tools_views.views')->createContentListView('newest_recipes', 'Newest recipes', 'recipe', ['block' => TRUE]);
    $this->assertTrue($made['success'], (string) ($made['error'] ?? ''));
    $this->container->get('plugin.manager.block')->clearCachedDefinitions();

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_place_block');
    foreach (['plugin_id' => 'views_block:newest_recipes', 'region' => 'content'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertFalse($tool->getResult()->isSuccess());
    $this->assertStringContainsString('views_block:newest_recipes-block_1', McpToolsToolBase::plainMessage($tool->getResult()->getMessage()), 'The block meant was not named.');
  }

}
