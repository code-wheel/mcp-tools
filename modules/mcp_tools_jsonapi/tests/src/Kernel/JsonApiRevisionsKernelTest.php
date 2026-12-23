<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_jsonapi\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An update through the JSON:API tool keeps revisions and waiting drafts.
 *
 * It saved into what is live with no new revision: a change had no
 * history where the content type asks for one (as Drupal's own JSON:API
 * keeps it), and on moderated content with a draft that waits the change
 * was public at once and the draft left behind (found 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_jsonapi')]
final class JsonApiRevisionsKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'serialization', 'jsonapi',
    'workflows', 'content_moderation', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_jsonapi',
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
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools', 'mcp_tools_jsonapi']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'note', 'name' => 'Note', 'new_revision' => FALSE])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * How many revisions a node has.
   */
  private function revisions(Node $node): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    return count($storage->getQuery()->allRevisions()->accessCheck(FALSE)->condition('nid', $node->id())->execute());
  }

  /**
   * Who made a revision and when is the site's to say, not the caller's.
   *
   * The tool stamped the new revision with the user and the time, then set
   * the fields given: revision_user and revision_created among them, so a
   * caller credited the revision to another user and dated it back (local
   * security review, 2026-11-28). Core's JSON:API stamps after the fields.
   */
  public function testTheRevisionAuthorAndTimeAreNotTheCallers(): void {
    // A node keeps these two from everyone by field access; a term, a
    // media item or a block does not.
    $this->enableModules(['taxonomy']);
    $this->installEntitySchema('taxonomy_term');
    // The container was built again: the connection's scopes with it.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags', 'new_revision' => TRUE])->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'Before']);
    $term->save();
    $other = $this->createUser();
    $result = $this->container->get('mcp_tools_jsonapi.service')->updateEntity('taxonomy_term', $term->uuid(), [
      'name' => 'After',
      'revision_user' => (int) $other->id(),
      'revision_created' => 1500000000,
    ]);
    $this->assertFalse($result['success'], 'A caller set the author and the time of a revision: ' . json_encode($result));
    $this->assertStringContainsString('revision_user', (string) ($result['error'] ?? ''));
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $newest = $storage->loadRevision($storage->getLatestRevisionId($term->id()));
    $this->assertNotSame((int) $other->id(), (int) $newest->getRevisionUserId());
    $this->assertNotSame(1500000000, (int) $newest->getRevisionCreationTime());
    $this->assertSame('Before', $newest->label(), 'Something was saved.');

    // Nor for a new one.
    $made = $this->container->get('mcp_tools_jsonapi.service')->createEntity('taxonomy_term', 'tags', ['name' => 'New', 'revision_user' => (int) $other->id()]);
    $this->assertFalse($made['success'], 'A caller credited a new revision to another user: ' . json_encode($made));
    $this->assertSame([], $storage->loadByProperties(['name' => 'New']));
  }

  /**
   * A type that asks for revisions gets one; a type that does not, none.
   */
  public function testAnUpdateKeepsARevisionWhereTheTypeAsks(): void {
    $service = $this->container->get('mcp_tools_jsonapi.service');
    $page = Node::create(['type' => 'page', 'title' => 'Before']);
    $page->save();
    $this->assertTrue($service->updateEntity('node', $page->uuid(), ['title' => 'After'])['success']);
    $this->assertSame(2, $this->revisions($page), 'The change left no revision behind.');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('After', $storage->load($page->id())->getTitle());
    $this->assertNotSame('', (string) $storage->load($page->id())->getRevisionLogMessage(), 'The revision does not say where it came from.');

    $note = Node::create(['type' => 'note', 'title' => 'Before']);
    $note->save();
    $this->assertTrue($service->updateEntity('node', $note->uuid(), ['title' => 'After'])['success']);
    $this->assertSame(1, $this->revisions($note), 'A type that keeps no revisions got one.');
  }

  /**
   * On moderated content the update goes to the draft that waits.
   */
  public function testAnUpdateGoesToTheWaitingDraft(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Live title', 'moderation_state' => 'published']);
    $node->save();
    $node->setTitle('Draft title');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();

    $result = $this->container->get('mcp_tools_jsonapi.service')->updateEntity('node', $node->uuid(), ['title' => 'Tool title']);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Live title', $storage->load($node->id())->getTitle(), 'The update went live past the workflow.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertSame('Tool title', $newest->getTitle());
    $this->assertSame('draft', $newest->get('moderation_state')->value);
    $this->assertStringContainsString('mcp_moderation_set_state', (string) $result['message'], 'The answer does not say the change waits.');
  }

}
