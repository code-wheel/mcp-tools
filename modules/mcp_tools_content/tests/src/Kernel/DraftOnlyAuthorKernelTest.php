<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;

/**
 * An author who may only make drafts does not publish through a tool.
 *
 * With a workflow, editing published content keeps its state, and keeping
 * "published" is a transition the author may not use. Content Moderation
 * says so when the content is validated. The save check of the tools
 * dropped what the unchanged content also failed, and the unchanged
 * content fails the same transition: the author's edit went live with no
 * review (local security review, 2026-11-28). Drupal's own form makes such
 * an edit a draft.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class DraftOnlyAuthorKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'workflows', 'content_moderation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_moderation',
  ];

  /**
   * The author's published page.
   */
  private int $nid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    // The first user is uid 1; the author comes after.
    $this->createUser();
    $author = $this->setUpCurrentUser([], [
      'access content', 'edit own article content', 'view own unpublished content', 'view latest version',
      'use editorial transition create_new_draft', 'mcp_tools use content',
    ]);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    // Published by an editor: the author may not publish.
    $node = Node::create(['type' => 'article', 'title' => 'Opening hours', 'uid' => $author->id(), 'moderation_state' => 'published']);
    $node->save();
    $this->nid = (int) $node->id();
  }

  /**
   * What is live now.
   */
  private function live(): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->load($this->nid);
  }

  /**
   * The newest revision.
   */
  private function newest(): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    return $storage->loadRevision($storage->getLatestRevisionId($this->nid));
  }

  /**
   * The edit tool makes the author's change a draft, as Drupal's form does.
   */
  public function testTheEditIsADraft(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_update_content');
    $tool->setInputValue('nid', $this->nid);
    $tool->setInputValue('updates', ['title' => 'Opening hours, new']);
    $tool->execute();
    $result = $tool->getResult();
    $said = McpToolsToolBase::plainMessage($result->getMessage());
    $this->assertSame('Opening hours', $this->live()->getTitle(), 'The author published past the workflow: ' . $said);
    $this->assertTrue($result->isSuccess(), 'The author may make a draft, as on the site: ' . $said);
    $this->assertSame('Opening hours, new', $this->newest()->getTitle());
    $this->assertSame('draft', $this->newest()->get('moderation_state')->value);
    $this->assertTrue($result->getContextValues()['draft'] ?? FALSE, 'The answer does not say that the change waits.');
  }

  /**
   * The state tool takes the state as it is, not as an edit would make it.
   *
   * It read the state after the draft step had changed it, and told the
   * author the content was "already in state 'draft'" while it was
   * published, saving nothing (focused review, 2026-11-28).
   */
  public function testTheStateToolReadsTheRealState(): void {
    $result = $this->container->get('mcp_tools_moderation.moderation')->setModerationState('node', $this->nid, 'draft');
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertTrue($result['data']['changed'] ?? FALSE, 'The tool took the content for a draft already: ' . json_encode($result));
    $this->assertSame('draft', $this->newest()->get('moderation_state')->value);
    $this->assertSame('Opening hours', $this->live()->getTitle());
  }

  /**
   * Content in a state with no transition to itself can still be edited.
   *
   * Archived has no transition to archived in the editorial workflow, and
   * asking whether a user may keep it threw: every edit of archived
   * content failed, for an administrator too (focused review, 2026-11-28).
   */
  public function testArchivedContentCanBeEdited(): void {
    $this->setCurrentUser(User::load(1));
    $node = $this->live();
    $node->set('moderation_state', 'archived');
    $node->setNewRevision(TRUE);
    $node->save();

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_update_content');
    $tool->setInputValue('nid', $this->nid);
    $tool->setInputValue('updates', ['title' => 'Opening hours, old']);
    $tool->execute();
    $this->assertTrue($tool->getResult()->isSuccess(), 'An edit of archived content failed: ' . McpToolsToolBase::plainMessage($tool->getResult()->getMessage()));
    $this->assertSame('Opening hours, old', $this->newest()->getTitle());

    $result = $this->container->get('mcp_tools_moderation.moderation')->setModerationState('node', $this->nid, 'published');
    $this->assertTrue($result['success'] ?? FALSE, 'Archived content could not be published again: ' . json_encode($result));
  }

  /**
   * Any save in a tool call that keeps a state the user may not use fails.
   */
  public function testASaveThatKeepsTheStateIsRefused(): void {
    $context = $this->container->get('mcp_tools.tool_call_context');
    $node = $this->live();
    $node->setTitle('Opening hours, live');
    $node->setNewRevision(TRUE);
    $context->enter();
    try {
      $node->save();
      $this->fail('A save that keeps "published" went through for an author who may not publish.');
    }
    catch (EntityStorageException $e) {
      // Drupal's storage wraps the refusal (SaveRefusedException).
      $this->assertStringContainsString('transition', $e->getMessage());
    }
    finally {
      $context->leave();
    }
    $this->assertSame('Opening hours', $this->live()->getTitle());
  }

}
