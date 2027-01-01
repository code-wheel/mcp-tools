<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_moderation\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\user\Entity\Role;

/**
 * What waits for a person, and who may act on it (editor lead 6).
 *
 * Content by state answered one state of one workflow. A review queue is
 * every state that waits (not published, not a default revision such as
 * archived), oldest first, with the moves out of it and the roles that may
 * make each.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_moderation')]
final class ReviewQueueKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'workflows', 'content_moderation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_moderation',
  ];

  /**
   * A site with no workflow has an empty queue, not an error.
   */
  public function testNoWorkflowIsNothingWaiting(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $tool = $this->runTool('mcp_moderation_review_queue');
    $result = $tool->getResult();
    $this->assertTrue($result->isSuccess(), 'Nothing waiting was answered as a failure: ' . McpToolsToolBase::plainMessage($result->getMessage()));
    $this->assertSame(0, $result->getContextValues()['total']);
  }

  /**
   * The queue: what waits, oldest first, the moves and who may make them.
   */
  public function testTheQueue(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $this->grantPermissions(Role::load('editor'), ['use editorial transition publish']);

    $old = Node::create(['type' => 'article', 'title' => 'Old draft', 'moderation_state' => 'draft', 'changed' => 1000]);
    $old->save();
    $live = Node::create(['type' => 'article', 'title' => 'Live', 'moderation_state' => 'published']);
    $live->save();
    $live->setTitle('Live, changed');
    $live->set('moderation_state', 'draft');
    $live->setNewRevision(TRUE);
    $live->save();
    Node::create(['type' => 'article', 'title' => 'Gone', 'moderation_state' => 'archived'])->save();

    $tool = $this->runTool('mcp_moderation_review_queue');
    $result = $tool->getResult();
    $this->assertTrue($result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()));
    $queue = $result->getContextValues()['queue'];

    $states = array_column($queue, 'state');
    $this->assertSame(['draft'], $states, 'Only the states that wait: not published, not archived.');
    $draft = $queue[0];
    $this->assertSame(['Old draft', 'Live, changed'], array_column($draft['items'], 'label'), 'Oldest first, a waiting draft of live content too.');
    $publish = array_values(array_filter($draft['transitions'], static fn($t) => $t['id'] === 'publish'))[0] ?? NULL;
    $this->assertNotNull($publish);
    $this->assertContains('editor', $publish['roles'], 'The roles that may publish were not named.');
  }

  /**
   * Who may move content is for "administer permissions", drafts for theirs.
   */
  public function testTheQueueOfSomeoneWhoMaySeeLess(): void {
    $this->testTheQueue();
    $writer = $this->createUser(['mcp_tools use moderation', 'access content', 'view own unpublished content', 'view latest version', 'use editorial transition create_new_draft']);
    Node::create(['type' => 'article', 'title' => 'My draft', 'moderation_state' => 'draft', 'uid' => $writer->id()])->save();
    $this->setCurrentUser($writer);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $values = $this->runTool('mcp_moderation_review_queue')->getResult()->getContextValues();
    $this->assertSame(['My draft'], array_column($values['queue'][0]['items'], 'label'));
    $this->assertSame(1, $values['total'], 'The count told of drafts the user may not see.');
    $this->assertNotSame([], $values['queue'][0]['transitions']);
    $this->assertSame([], array_column($values['queue'][0]['transitions'], 'roles'), 'Which role may do what was told.');
  }

}
