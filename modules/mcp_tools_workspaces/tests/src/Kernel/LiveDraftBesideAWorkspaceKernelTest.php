<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_workspaces\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\workspaces\Entity\Workspace;

/**
 * In Live, a draft that waits in Live is still the version to edit.
 *
 * With Workspaces on, the tools took what is live as the version to edit in
 * Live, so that a workspace's staged revision is never taken (1.0.0-beta33).
 * That also left out a draft a workflow holds in Live itself: the edit
 * started from the published text and the waiting draft was buried under
 * it, the fault LatestRevision is there to prevent. What a workspace stages
 * carries the workspace's name on its revision; a draft of Live carries none.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_workspaces')]
final class LiveDraftBesideAWorkspaceKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'workflows', 'content_moderation', 'workspaces', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_workspaces',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('workspace');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->container->get('module_handler')->loadInclude('workspaces', 'install');
    $this->installSchema('workspaces', array_keys(workspaces_schema()));
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools', 'mcp_tools_workspaces']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'page');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    Workspace::create(['id' => 'b', 'label' => 'B'])->save();
  }

  /**
   * The draft of Live is found, and an edit in Live builds on it.
   */
  public function testADraftOfLiveIsTheVersionToEdit(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Published text', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $node->setTitle('Draft text');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();
    $draftId = (int) $node->getRevisionId();
    $this->assertFalse($this->container->get('workspaces.manager')->hasActiveWorkspace());

    $entityTypeManager = $this->container->get('entity_type.manager');
    $storage = $entityTypeManager->getStorage('node');
    $storage->resetCache();
    $found = LatestRevision::load($entityTypeManager, 'node', $nid);
    $this->assertSame('Draft text', $found->label(), 'In Live, with Workspaces on, the draft that waits in Live is not the version found.');
    $this->assertSame($draftId, (int) $found->getRevisionId());

    // What is live stays live.
    $storage->resetCache();
    $this->assertSame('Published text', $storage->load($nid)->label());

    // An edit through the tools builds on the draft and leaves what is live.
    $result = $this->container->get('mcp_tools_content.content')->updateContent($nid, ['title' => 'Draft text, edited']);
    $this->assertTrue($result['success'], json_encode($result));
    $storage->resetCache();
    $this->assertSame('Published text', $storage->load($nid)->label(), 'The edit of a waiting draft went live.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($nid));
    $this->assertSame('Draft text, edited', $newest->label());
    $this->assertSame('draft', $newest->get('moderation_state')->value);
  }

  /**
   * Once a workspace is published, what it staged is the version to edit.
   */
  public function testWhatAPublishedWorkspaceBroughtIsFound(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Before', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $entityTypeManager = $this->container->get('entity_type.manager');
    $storage = $entityTypeManager->getStorage('node');
    $this->container->get('workspaces.manager')->executeInWorkspace('b', function () use ($storage, $nid): void {
      $storage->resetCache();
      $staged = $storage->load($nid);
      $staged->setTitle('Brought by B');
      $staged->set('moderation_state', 'published');
      $staged->save();
    });
    $storage->resetCache();
    $this->assertSame('Before', LatestRevision::load($entityTypeManager, 'node', $nid)->label(), 'What B stages is the version to edit in Live.');

    Workspace::load('b')->publish();
    $storage->resetCache();
    $this->assertSame('Brought by B', $storage->load($nid)->label());
    $this->assertSame('Brought by B', LatestRevision::load($entityTypeManager, 'node', $nid)->label(), 'After B was published, the version to edit in Live is an older one.');
  }

}
