<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_undo\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An undo takes back the one change, on a draft and in one language.
 *
 * The journal took what is live as "the revision before", and the undo
 * made it live again. For an edit of a draft that waits, that put the whole
 * draft behind a new live revision; for an edit of one language, it put
 * back the source language, which had not changed (found 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_undo')]
final class UndoDraftsAndLanguagesKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'language', 'content_translation',
    'workflows', 'content_moderation', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content',
    'mcp_tools_translate', 'mcp_tools_moderation', 'mcp_tools_undo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('mcp_tool_call');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools', 'mcp_tools_undo']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ConfigurableLanguage::createFromLangcode('de')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    FieldStorageConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'bundle' => 'page', 'translatable' => TRUE])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Runs a change as one tool call, and gives the call's id.
   */
  private function call(callable $change): string {
    $context = $this->container->get('mcp_tools.tool_call_context');
    $context->enter();
    try {
      $id = (string) $context->getCorrelationId();
      $change();
    }
    finally {
      $context->leave();
    }
    return $id;
  }

  /**
   * The undo of an edit of a waiting draft leaves the draft as it was.
   */
  public function testAnEditOfADraftIsUndoneOnTheDraft(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Live title', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $node->setTitle('Draft title');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();

    $call = $this->call(function () use ($nid) {
      $result = $this->container->get('mcp_tools_content.content')->updateContent($nid, ['title' => 'Tool title']);
      $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    });
    $result = $this->container->get('mcp_tools_undo.undo')->undo($call);
    $this->assertTrue($result['success'], json_encode($result));

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Live title', $storage->load($nid)->getTitle(), 'What is live changed.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($nid));
    $this->assertSame('Draft title', $newest->getTitle(), 'The draft is not back as it was.');
    $this->assertFalse($newest->isDefaultRevision(), 'The undo put a new live revision over the draft.');
    $this->assertSame('draft', $newest->get('moderation_state')->value);
  }

  /**
   * The undo of a call that published a waiting draft takes it off again.
   *
   * The journal named the draft as the revision before, and the undo made
   * a new draft of it: what the call published stayed live, and the undo
   * said "Undone" (local security review, 2026-11-28).
   */
  public function testAPublishOfADraftIsUndone(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Live title', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $node->setTitle('Draft title');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();

    $call = $this->call(function () use ($nid) {
      $result = $this->container->get('mcp_tools_moderation.moderation')->setModerationState('node', $nid, 'published');
      $this->assertTrue($result['success'], json_encode($result));
    });
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Draft title', $storage->load($nid)->getTitle(), 'The call did not publish the draft.');

    $result = $this->container->get('mcp_tools_undo.undo')->undo($call);
    $this->assertTrue($result['success'], json_encode($result));
    $storage->resetCache();
    $this->assertSame('Live title', $storage->load($nid)->getTitle(), 'What the call published is still live after the undo.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($nid));
    $this->assertSame('Draft title', $newest->getTitle(), 'The draft is not back.');
    $this->assertFalse($newest->isDefaultRevision());
    $this->assertSame('draft', $newest->get('moderation_state')->value);
  }

  /**
   * The undo of an edit of one language puts that language back.
   */
  public function testAnEditOfOneLanguageIsUndone(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Winter plan', 'field_summary' => 'First.', 'status' => 1]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Plan d\'hiver', 'field_summary' => 'Premier.', 'status' => 1])->save();
    $nid = (int) $node->id();

    $call = $this->call(function () use ($nid) {
      $result = $this->container->get('mcp_tools_translate.translation')->updateTranslation($nid, 'fr', ['field_summary' => 'Deuxième.']);
      $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    });
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Deuxième.', $storage->load($nid)->getTranslation('fr')->get('field_summary')->value);

    $result = $this->container->get('mcp_tools_undo.undo')->undo($call);
    $this->assertTrue($result['success'], json_encode($result));
    $storage->resetCache();
    $this->assertSame('Premier.', $storage->load($nid)->getTranslation('fr')->get('field_summary')->value, 'The French edit was not undone.');
    $this->assertSame('First.', $storage->load($nid)->get('field_summary')->value);
  }

  /**
   * A deleted item comes back with every language it had.
   */
  public function testADeletedItemComesBackWithItsLanguages(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Winter plan', 'field_summary' => 'First.', 'status' => 1]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Plan d\'hiver', 'field_summary' => 'Premier.', 'status' => 1])->save();
    $nid = (int) $node->id();

    $call = $this->call(function () use ($nid) {
      $this->container->get('entity_type.manager')->getStorage('node')->load($nid)->delete();
    });
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertNull($storage->load($nid));

    $result = $this->container->get('mcp_tools_undo.undo')->undo($call);
    $this->assertTrue($result['success'], json_encode($result));
    $storage->resetCache();
    $back = $storage->load($nid);
    $this->assertNotNull($back, 'The deleted item was not made again.');
    $this->assertSame('First.', $back->get('field_summary')->value);
    $this->assertTrue($back->hasTranslation('fr'), 'The French version did not come back.');
    $this->assertSame('Premier.', $back->getTranslation('fr')->get('field_summary')->value);
  }

  /**
   * A save that makes no new revision: one language's change is undone.
   *
   * A term, a paragraph or a menu link is saved in place. The journal kept
   * the source language's values, so the undo of a French change put
   * nothing back, and a translation the call added stayed.
   */
  public function testAnEditInPlaceOfOneLanguageIsUndone(): void {
    $this->installEntitySchema('taxonomy_term');
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->container->get('content_translation.manager')->setEnabled('taxonomy_term', 'tags', TRUE);
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour']);
    $term->save();
    $term->addTranslation('fr', ['name' => 'Couleur'])->save();
    $tid = (int) $term->id();
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');

    $changed = $this->call(function () use ($storage, $tid) {
      $french = $storage->load($tid)->getTranslation('fr');
      $french->setName('Teinte');
      $french->save();
    });
    $storage->resetCache();
    $this->assertSame('Teinte', $storage->load($tid)->getTranslation('fr')->getName());
    $result = $this->container->get('mcp_tools_undo.undo')->undo($changed);
    $this->assertTrue($result['success'], json_encode($result));
    $storage->resetCache();
    $this->assertSame('Couleur', $storage->load($tid)->getTranslation('fr')->getName(), 'The French name was not put back.');
    $this->assertSame('Colour', $storage->load($tid)->getName());

    $added = $this->call(function () use ($storage, $tid) {
      $storage->load($tid)->addTranslation('de', ['name' => 'Farbe'])->save();
    });
    $storage->resetCache();
    $this->assertTrue($storage->load($tid)->hasTranslation('de'));
    $result = $this->container->get('mcp_tools_undo.undo')->undo($added);
    $this->assertTrue($result['success'], json_encode($result));
    $storage->resetCache();
    $this->assertFalse($storage->load($tid)->hasTranslation('de'), 'The version the call added is still there.');
    $this->assertSame('Couleur', $storage->load($tid)->getTranslation('fr')->getName());
  }

}
