<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A publish whose save throws leaves a line in the audit log.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class PublishFailureLineKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'filter', 'text', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content'];

  /**
   * The save breaks: the failure is logged.
   */
  public function testAFailedSaveIsLogged(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $node = Node::create(['type' => 'page', 'title' => 'Draft', 'status' => 0]);
    $node->save();
    // Every save of a node writes its grants: without the table it throws.
    $this->container->get('database')->schema()->dropTable('node_access');

    $result = $this->container->get('mcp_tools_content.content')->setPublishStatus((int) $node->id(), TRUE);
    $this->assertFalse($result['success'], json_encode($result));
    $lines = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['variables'])
      ->condition('type', 'mcp_tools')
      ->execute()
      ->fetchCol();
    $this->assertStringContainsString('publish_content', implode("\n", $lines), 'A failed publish left no audit line.');
  }

}
