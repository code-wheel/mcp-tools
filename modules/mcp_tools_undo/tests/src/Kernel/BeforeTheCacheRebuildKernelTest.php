<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_undo\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_undo\Hook\McpToolsUndoHooks;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A change that cannot be noted for undo is taken back by Drupal.
 *
 * Between an update of the code and the cache rebuild, Drupal makes the
 * hooks class as its old container says: without arguments.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_undo')]
final class BeforeTheCacheRebuildKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_undo',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register(McpToolsUndoHooks::class, McpToolsUndoHooks::class)->setPublic(TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('mcp_tool_call');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools', 'mcp_tools_undo']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
  }

  /**
   * In a tool call nothing changes; outside one everything works.
   */
  public function testDrupalTakesTheChangeBack(): void {
    $node = Node::create(['type' => 'page', 'title' => 'As it was', 'status' => 1]);
    $node->save();
    $nid = (int) $node->id();
    $stored = function () use ($nid): ?NodeInterface {
      $storage = $this->container->get('entity_type.manager')->getStorage('node');
      $storage->resetCache();
      return $storage->load($nid);
    };
    $count = fn(): int => (int) $this->container->get('database')->select('node')->countQuery()->execute()->fetchField();

    $changes = [
      'a delete' => static fn() => $stored()->delete(),
      'a change' => static fn() => $stored()->setTitle('Changed')->save(),
      'a new item' => static fn() => Node::create(['type' => 'page', 'title' => 'New'])->save(),
    ];
    $context = $this->container->get('mcp_tools.tool_call_context');
    foreach ($changes as $what => $change) {
      $context->enter();
      $refused = NULL;
      try {
        $change();
      }
      catch (\Exception $e) {
        $refused = $e->getMessage();
      }
      finally {
        $context->leave();
      }
      $this->assertStringContainsString('drush cr', (string) $refused, "$what went through and is not in the journal.");
      $this->assertSame('As it was', $stored()?->getTitle(), "$what was refused and is there all the same.");
      $this->assertSame(1, $count(), $what);
    }

    // A person's own changes on the site.
    $changes['a change']();
    $this->assertSame('Changed', $stored()->getTitle());
    $changes['a delete']();
    $this->assertNull($stored());
  }

}
