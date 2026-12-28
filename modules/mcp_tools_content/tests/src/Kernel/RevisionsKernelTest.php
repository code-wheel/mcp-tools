<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * The revisions of content: listed, compared, and one restored.
 *
 * Undo covers what a tool call did; an earlier version made by a person
 * had no way back (editor lead 5). Restoring makes a new revision from the
 * old one, as Drupal's own revert form does; on moderated content it is a
 * draft, so the workflow is not passed by.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class RevisionsKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'workflows', 'content_moderation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->runTool($id, $input);
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * A page with three revisions: its first, second and third titles.
   *
   * @return array{0: int, 1: int[]}
   *   The node ID and its revision IDs, oldest first.
   */
  private function pageWithHistory(string $type = 'page'): array {
    $node = Node::create(['type' => $type, 'title' => 'First', 'status' => 1] + ($type === 'article' ? ['moderation_state' => 'published'] : []));
    $node->setRevisionLogMessage('Made');
    $node->save();
    $ids = [(int) $node->getRevisionId()];
    foreach (['Second', 'Third'] as $title) {
      $node->setTitle($title);
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage("Renamed to $title");
      if ($type === 'article') {
        $node->set('moderation_state', 'published');
      }
      $node->save();
      $ids[] = (int) $node->getRevisionId();
    }
    return [(int) $node->id(), $ids];
  }

  /**
   * List, compare and restore; the restored version is a new revision.
   */
  public function testListCompareAndRestore(): void {
    [$nid, $ids] = $this->pageWithHistory();

    [$ok, $message, $data] = $this->call('mcp_content_list_revisions', ['nid' => $nid]);
    $this->assertTrue($ok, $message);
    $listed = array_column($data['revisions'], 'revision_id');
    $this->assertSame(array_reverse($ids), array_map('intval', $listed), 'Newest first.');
    $this->assertTrue($data['revisions'][0]['current']);
    $this->assertSame('Renamed to Third', $data['revisions'][0]['log']);

    [$ok, $message, $data] = $this->call('mcp_content_compare_revisions', ['nid' => $nid, 'from' => $ids[0], 'to' => $ids[2]]);
    $this->assertTrue($ok, $message);
    $this->assertSame(['from' => 'First', 'to' => 'Third'], $data['changes']['title'] ?? NULL);

    [$ok, $message, $data] = $this->call('mcp_content_restore_revision', ['nid' => $nid, 'revision_id' => $ids[0]]);
    $this->assertTrue($ok, $message);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $node = Node::load($nid);
    $this->assertSame('First', $node->getTitle());
    $this->assertNotContains((int) $node->getRevisionId(), $ids, 'No new revision was made.');
    $this->assertStringContainsString((string) $ids[0], (string) $node->getRevisionLogMessage());

    // The current revision cannot be restored; a revision of other content
    // is not this content's.
    [$ok] = $this->call('mcp_content_restore_revision', ['nid' => $nid, 'revision_id' => (int) $node->getRevisionId()]);
    $this->assertFalse($ok);
    [$other] = $this->pageWithHistory();
    [$ok, $message] = $this->call('mcp_content_restore_revision', ['nid' => $other, 'revision_id' => $ids[1]]);
    $this->assertFalse($ok, 'A revision of other content was restored here.');
  }

  /**
   * On moderated content the restored version waits as a draft.
   */
  public function testAModeratedRestoreIsADraft(): void {
    [$nid, $ids] = $this->pageWithHistory('article');
    [$ok, $message] = $this->call('mcp_content_restore_revision', ['nid' => $nid, 'revision_id' => $ids[0]]);
    $this->assertTrue($ok, $message);
    $this->assertStringContainsString('mcp_moderation_set_state', $message);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('Third', Node::load($nid)->getTitle(), 'The restore went live past the workflow.');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertSame('First', $storage->loadRevision($storage->getLatestRevisionId($nid))->getTitle());
  }

  /**
   * Drupal's revision permissions decide.
   */
  public function testRevisionAccessDecides(): void {
    [$nid, $ids] = $this->pageWithHistory();
    $this->setUpCurrentUser([], ['mcp_tools use content', 'access content', 'edit any page content']);
    [$ok, $said] = $this->call('mcp_content_list_revisions', ['nid' => $nid]);
    $this->assertFalse($ok, 'Revisions were listed without the permission to view them.');
    $this->assertStringNotContainsString("'mcp_tools use", $said, 'The tool itself has to refuse, not its permission.');
    [$ok, $said] = $this->call('mcp_content_restore_revision', ['nid' => $nid, 'revision_id' => $ids[0]]);
    $this->assertFalse($ok, 'A revision was restored without the permission to revert.');
    $this->assertStringNotContainsString("'mcp_tools use", $said, 'The tool itself has to refuse, not its permission.');
  }

}
