<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_structure\Service\ContentTypeService;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A content type deleted with force takes its content with it.
 *
 * The tool deleted the type only and said its content was deleted. The
 * nodes stayed, of a type that was gone: Drupal's own form refuses this,
 * as such nodes break the pages and lists that load them.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class ForceDeleteTypeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    // The first account is uid 1, which passes every access check.
    $this->createUser();
    foreach (['One', 'Two', 'Three'] as $title) {
      Node::create(['type' => 'page', 'title' => $title, 'uid' => 1])->save();
    }
    Node::create(['type' => 'article', 'title' => 'Kept', 'uid' => 1])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls the tool as a model does: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function delete(string $id): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_content_type');
    $tool->setInputValue('id', $id);
    $tool->setInputValue('force', TRUE);
    $tool->execute();
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * The nodes of a type, as stored now.
   */
  private function stored(string $type): int {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    return (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(FALSE)->condition('type', $type)->count()->execute();
  }

  /**
   * With force, the content goes first and the answer says how much.
   */
  public function testForceDeletesTheContentToo(): void {
    $this->setUpCurrentUser([], [], TRUE);
    [$ok, $message, $data] = $this->delete('page');
    $this->assertTrue($ok, $message);
    $this->assertSame(0, $this->stored('page'), 'The nodes of the deleted type are still there: ' . $message);
    $this->assertNull(NodeType::load('page'));
    $this->assertSame(3, $data['deleted_content'] ?? NULL, $message);
    $this->assertSame(1, $this->stored('article'), 'Content of another type was deleted.');
  }

  /**
   * More than one call can delete: the type stays until its content is gone.
   */
  public function testABigTypeGoesInParts(): void {
    $this->setUpCurrentUser([], [], TRUE);
    // Limits with room for a whole part: the part is FORCE_BATCH here.
    $this->roomyLimits();
    $over = ContentTypeService::FORCE_BATCH - 3 + 1;
    for ($i = 0; $i < $over; $i++) {
      Node::create(['type' => 'page', 'title' => "More $i", 'uid' => 1])->save();
    }
    [$ok, $message, $data] = $this->delete('page');
    $this->assertTrue($ok, $message);
    $this->assertSame(ContentTypeService::FORCE_BATCH, $data['deleted_content'] ?? NULL, $message);
    $this->assertSame(1, $this->stored('page'));
    $this->assertNotNull(NodeType::load('page'), 'The type went while it had content.');
    $this->assertStringContainsString('call again with force', $message);

    [$ok, $message, $data] = $this->delete('page');
    $this->assertTrue($ok, $message);
    $this->assertSame(1, $data['deleted_content'] ?? NULL, $message);
    $this->assertNull(NodeType::load('page'));
  }

  /**
   * Under the write limits a new site has, the part is what they allow.
   *
   * With limits on by default (1.0.0-beta48), a type with more content
   * than the limits allow at once was refused whole, with "split it into
   * calls", which a caller cannot do for a type. Now each call deletes what
   * the limits allow and says to call again; with nothing allowed, it is
   * refused with the wait, and nothing is deleted.
   */
  public function testUnderTheWriteLimitsABigTypeGoesInTheirParts(): void {
    $this->setUpCurrentUser([], [], TRUE);
    $deletesPerHour = (int) $this->config('mcp_tools.settings')->get('rate_limiting.max_deletes_per_hour');
    $this->assertTrue((bool) $this->config('mcp_tools.settings')->get('rate_limiting.enabled'));
    $this->assertLessThan(ContentTypeService::FORCE_BATCH, $deletesPerHour);
    for ($i = 0; $i < $deletesPerHour + 10; $i++) {
      Node::create(['type' => 'page', 'title' => "More $i", 'uid' => 1])->save();
    }
    $before = $this->stored('page');

    // The call counts one delete for the type, then one per node.
    $part = $deletesPerHour - 1;
    [$ok, $message, $data] = $this->delete('page');
    $this->assertTrue($ok, $message);
    $this->assertSame($part, $data['deleted_content'] ?? NULL, $message);
    $this->assertSame($before - $part, $this->stored('page'));
    $this->assertNotNull(NodeType::load('page'), 'The type went while it had content.');
    $this->assertStringContainsString('call again with force', $message);

    [$ok, $message] = $this->delete('page');
    $this->assertFalse($ok, 'A call with no delete left in the hour deleted: ' . $message);
    $this->assertStringContainsString('Rate limit', $message);
    $this->assertSame($before - $part, $this->stored('page'), 'A refused call deleted content.');
  }

  /**
   * Write limits with room for anything these tests do.
   */
  private function roomyLimits(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.max_writes_per_minute', 10000)
      ->set('rate_limiting.max_writes_per_hour', 10000)
      ->set('rate_limiting.max_deletes_per_hour', 10000)
      ->save();
  }

  /**
   * Content the user may not delete stops it, before anything is deleted.
   */
  public function testContentTheUserMayNotDeleteStopsIt(): void {
    $this->setUpCurrentUser([], ['administer content types', 'access content']);
    [$ok, $message] = $this->delete('page');
    $this->assertFalse($ok, $message);
    $this->assertSame(3, $this->stored('page'), 'Nodes were deleted by a user who may not delete them.');
    $this->assertNotNull(NodeType::load('page'));
    $this->assertStringContainsString('Nothing was deleted', $message);
  }

}
