<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_batch\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The batch tools do not set a status that a workflow decides.
 *
 * On moderated content Content Moderation sets the status from the state
 * on save. The batch tools set it anyway and answered "published" for a
 * node that stayed a draft. The content tools refuse it and point to the
 * moderation tools; the batch tools do the same now, item by item.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_batch')]
final class BatchModeratedKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'workflows', 'content_moderation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_batch',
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
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool as a model does: whether it worked, what it said, its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * Whether a node is published, as stored now.
   */
  private function published(int $nid): bool {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    return Node::load($nid)->isPublished();
  }

  /**
   * Publish and update refuse the moderated item; the other one is done.
   */
  public function testAWorkflowDecidesTheStatus(): void {
    $draft = Node::create(['type' => 'article', 'title' => 'Draft', 'moderation_state' => 'draft']);
    $draft->save();
    $page = Node::create(['type' => 'page', 'title' => 'Page', 'status' => 0]);
    $page->save();

    [, $message, $data] = $this->call('mcp_batch_publish', ['ids' => [(int) $draft->id(), (int) $page->id()], 'publish' => TRUE]);
    $this->assertFalse($this->published((int) $draft->id()));
    $this->assertTrue($this->published((int) $page->id()), $message);
    $said = json_encode($data);
    $this->assertStringContainsString('mcp_moderation_set_state', $said, 'The moderated node was not refused: ' . $message . ' ' . $said);
    $this->assertSame([(int) $page->id()], array_map('intval', array_column($data['processed'] ?? $data['published'] ?? [], 'nid')), $said);

    [, $message, $data] = $this->call('mcp_batch_update_content', ['updates' => [['id' => (int) $draft->id(), 'fields' => ['status' => TRUE]]]]);
    $this->assertFalse($this->published((int) $draft->id()));
    $this->assertStringContainsString('mcp_moderation_set_state', json_encode($data) . $message, 'The status update was not refused: ' . $message);
  }

  /**
   * A status given for new moderated content is refused for that item.
   */
  public function testANewModeratedItemTakesNoStatus(): void {
    [, $message, $data] = $this->call('mcp_batch_create_content', ['content_type' => 'article', 'items' => [['title' => 'New', 'status' => 1]]]);
    $this->assertStringContainsString('mcp_moderation_set_state', json_encode($data) . $message, 'A status for new moderated content was taken: ' . $message);
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['title' => 'New']));
  }

  /**
   * A batch update goes to the draft that waits, not past it.
   *
   * It loaded what is live: the change was public at once, and the draft
   * that waited was left behind a newer revision. The single update was
   * fixed for this in beta27; the batch was not (found 2026-11-28).
   */
  public function testAnUpdateGoesToTheWaitingDraft(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Live title', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $node->setTitle('Draft title');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();

    [$ok, $message, $data] = $this->call('mcp_batch_update_content', ['updates' => [['id' => $nid, 'fields' => ['title' => 'Batch title']]]]);
    $this->assertSame(1, $data['updated_count'] ?? NULL, $message . ' ' . json_encode($data));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Live title', $storage->load($nid)->getTitle(), 'The update went live past the workflow.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($nid));
    $this->assertSame('Batch title', $newest->getTitle(), 'The update is not in the newest revision.');
    $this->assertSame('draft', $newest->get('moderation_state')->value);
    $this->assertTrue($data['updated'][0]['draft'] ?? FALSE, 'The answer does not say the change waits: ' . json_encode($data));
    $this->assertStringContainsString('mcp_moderation_set_state', $message . json_encode($data));
  }

}
