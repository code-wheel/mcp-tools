<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An owner that is not a user is refused, by every tool that takes one.
 *
 * Node::preSave() makes user 0 the owner when the uid given cannot be
 * loaded, before any presave hook. A tool that let an owner through would
 * answer success with the content owned by anonymous. Noted in beta25 from
 * reading the code; this runs it.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class OwnerIsAUserKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'serialization', 'jsonapi', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_batch', 'mcp_tools_jsonapi',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_jsonapi']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // User 1, who may set an owner.
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * How many nodes there are.
   */
  private function nodes(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Create, update, batch and JSON:API each refuse uid 9999.
   */
  public function testAnOwnerThatIsNotAUserIsRefused(): void {
    $content = $this->container->get('mcp_tools_content.content');
    $batch = $this->container->get('mcp_tools_batch.batch');
    $jsonapi = $this->container->get('mcp_tools_jsonapi.service');

    $result = $content->createContent('page', 'A', ['uid' => 9999]);
    $this->assertFalse($result['success'], 'Content was made with an owner that is not a user.');
    $this->assertStringContainsString('uid', (string) $result['error']);
    $this->assertSame(0, $this->nodes());

    $result = $batch->createMultipleContent('page', [['title' => 'B', 'uid' => 9999]]);
    $this->assertFalse($result['success'], 'A batch made content with an owner that is not a user.');
    $result = $batch->createMultipleContent('page', [['title' => 'C', 'fields' => ['uid' => 9999]]]);
    $this->assertFalse($result['success'], 'A batch made content with an owner that is not a user.');
    $this->assertSame(0, $this->nodes());

    $result = $jsonapi->createEntity('node', 'page', ['title' => 'D', 'uid' => 9999]);
    $this->assertFalse($result['success'], 'JSON:API made content with an owner that is not a user.');
    $this->assertSame(0, $this->nodes());

    // An update keeps the owner it had.
    $node = Node::create(['type' => 'page', 'title' => 'Kept', 'uid' => 1]);
    $node->save();
    $this->assertFalse($content->updateContent((int) $node->id(), ['uid' => 9999])['success'], 'An update gave content an owner that is not a user.');
    $this->assertFalse($batch->updateMultipleContent([['nid' => (int) $node->id(), 'fields' => ['uid' => 9999]]])['success']);
    $this->assertFalse($jsonapi->updateEntity('node', $node->uuid(), ['uid' => 9999])['success']);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame(1, (int) Node::load($node->id())->getOwnerId());
  }

}
