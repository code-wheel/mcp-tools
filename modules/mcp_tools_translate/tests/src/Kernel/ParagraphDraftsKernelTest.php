<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Paragraph text on moderated content, in two languages.
 *
 * The translate tools save a paragraph's translation by itself. With a
 * workflow, what is live and what waits are two revisions of the page and
 * of its paragraphs. What each page shows is asked of the page's own
 * revision, as a visitor gets it (lead 3 of the second look, 2026-11-28:
 * not tested before, so nothing was known either way).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class ParagraphDraftsKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'file', 'language', 'content_translation',
    'entity_reference_revisions', 'paragraphs', 'workflows', 'content_moderation', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_translate', 'mcp_tools_moderation',
  ];

  /**
   * The node and the paragraph of the test.
   */
  private int $nid;

  /**
   * The paragraph's ID.
   */
  private string $pid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_sections',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'paragraph'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create(['field_name' => 'field_sections', 'entity_type' => 'node', 'bundle' => 'article', 'translatable' => FALSE])->save();
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'paragraph', 'type' => 'string', 'translatable' => TRUE])->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'paragraph', 'bundle' => 'text_block', 'translatable' => TRUE])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->container->get('content_translation.manager')->setEnabled('paragraph', 'text_block', TRUE);
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $paragraph = Paragraph::create(['type' => 'text_block', 'langcode' => 'en', 'field_text' => 'EN live']);
    $paragraph->save();
    $node = Node::create(['type' => 'article', 'title' => 'EN title', 'langcode' => 'en', 'field_sections' => [$paragraph], 'moderation_state' => 'published']);
    $node->save();
    $this->nid = (int) $node->id();
    $this->pid = (string) $paragraph->id();
  }

  /**
   * The paragraph text one revision of the page shows in one language.
   */
  private function shown(NodeInterface $revision, string $langcode): string {
    $paragraph = $revision->get('field_sections')->entity;
    $paragraph = $paragraph->hasTranslation($langcode) ? $paragraph->getTranslation($langcode) : $paragraph;
    return (string) $paragraph->get('field_text')->value;
  }

  /**
   * What is live.
   */
  private function live(): NodeInterface {
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->load($this->nid);
  }

  /**
   * The newest version of one language.
   */
  private function newest(string $langcode): NodeInterface {
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->loadRevision($storage->getLatestTranslationAffectedRevisionId($this->nid, $langcode))->getTranslation($langcode);
  }

  /**
   * Moves one language to a state with the moderation tool.
   */
  private function setState(string $langcode, string $state): void {
    $result = $this->container->get('mcp_tools_moderation.moderation')->setModerationState('node', $this->nid, $state, '', $langcode);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
  }

  /**
   * A new translation waits with its paragraph text, then goes live with it.
   */
  public function testANewTranslationWaitsWithItsParagraphs(): void {
    $result = $this->container->get('mcp_tools_translate.translation')->translateContent($this->nid, 'fr', [
      'title' => 'FR titre',
      'paragraphs' => [$this->pid => ['field_text' => 'FR texte']],
    ]);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));

    $live = $this->live();
    $this->assertFalse($live->hasTranslation('fr'), 'The French page went live past the workflow.');
    $this->assertSame('EN live', $this->shown($live, 'en'), 'The English page changed.');

    $this->setState('fr', 'published');
    $live = $this->live();
    $this->assertTrue($live->hasTranslation('fr'));
    $this->assertSame('FR texte', $this->shown($live, 'fr'), 'The French page is live without its paragraph text.');
    $this->assertSame('EN live', $this->shown($live, 'en'));
  }

  /**
   * A French update beside an English draft: neither takes the other's text.
   */
  public function testAnUpdateBesideAnotherLanguagesDraft(): void {
    $translations = $this->container->get('mcp_tools_translate.translation');
    $made = $translations->translateContent($this->nid, 'fr', ['title' => 'FR titre', 'paragraphs' => [$this->pid => ['field_text' => 'FR texte']]]);
    $this->assertTrue($made['success'], (string) ($made['error'] ?? ''));
    $this->setState('fr', 'published');

    // An English draft with another paragraph text, as the edit form makes
    // it: a new revision of the page and of its paragraph.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $draft = $storage->createRevision($storage->load($this->nid), FALSE);
    $paragraph = $draft->get('field_sections')->entity;
    $paragraph->set('field_text', 'EN draft');
    $paragraph->setNeedsSave(TRUE);
    $draft->set('moderation_state', 'draft');
    $draft->save();
    $this->assertSame('EN live', $this->shown($this->live(), 'en'));
    $this->assertSame('EN draft', $this->shown($this->newest('en'), 'en'));

    $updated = $translations->updateTranslation($this->nid, 'fr', ['paragraphs' => [$this->pid => ['field_text' => 'FR mis à jour']]]);
    $this->assertTrue($updated['success'], (string) ($updated['error'] ?? ''));
    $live = $this->live();
    $this->assertSame('FR mis à jour', $this->shown($live, 'fr'), 'The French update is not live.');
    $this->assertSame('EN live', $this->shown($live, 'en'), 'The English draft text went live with the French update.');
    $this->assertSame('EN draft', $this->shown($this->newest('en'), 'en'), 'The English draft lost its paragraph text.');

    // The English draft is published: French keeps its update.
    $this->setState('en', 'published');
    $live = $this->live();
    $this->assertSame('EN draft', $this->shown($live, 'en'), 'The English draft did not go live.');
    $this->assertSame('FR mis à jour', $this->shown($live, 'fr'), 'Publishing English put the old French paragraph text back.');
  }

}
