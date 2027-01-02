<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A text in a format the user may not use is not theirs to write.
 *
 * Drupal's form locks such a text. The save guard drops what was wrong
 * before the save, and "this format is not a valid choice" is the same line
 * for the old text and for a new one: a user without full_html put a script
 * in a text an administrator had written in it (audit before 1.0.0).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class TextFormatsAreAskedKernelTest extends KernelTestBase {

  use RunsToolsTrait;
  use UserCreationTrait;

  private const SCRIPT = '<script>alert(1)</script>';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'taxonomy', 'language', 'content_translation', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_structure', 'mcp_tools_translate',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML'])->save();
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Body'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->createUser([], 'owner');
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.entity_access', TRUE)
      ->save();
    $this->asEditor([]);
  }

  /**
   * A session of a user who may edit all of it, with these permissions too.
   */
  private function asEditor(array $more): void {
    $this->setUpCurrentUser([], array_merge([
      'access content', 'edit any page content', 'edit terms in tags', 'translate page node', 'create content translations',
      'update content translations', 'use text format basic_html', 'mcp_tools use content', 'mcp_tools use structure',
      'mcp_tools use translation',
    ], $more));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The page of an administrator, written in full_html.
   */
  private function page(): Node {
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'uid' => 1, 'status' => 1, 'body' => ['value' => '<p>Ours</p>', 'format' => 'full_html']]);
    $node->save();
    return $node;
  }

  /**
   * What is stored now, in each revision and language, as one text.
   */
  private function stored(string $type, int|string $id): string {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $storage->resetCache();
    $all = [];
    foreach (array_keys($storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition($storage->getEntityType()->getKey('id'), $id)->execute()) as $revision) {
      $entity = $storage->loadRevision($revision);
      foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
        $all[] = $entity->getTranslation($langcode)->toArray();
      }
    }
    return json_encode($all, JSON_UNESCAPED_SLASHES);
  }

  /**
   * Runs a tool that must be refused, for the format.
   */
  private function assertRefused(string $tool, array $values, string $type, int|string $id): void {
    $result = $this->runTool($tool, $values)->getResult();
    $this->assertStringNotContainsString(self::SCRIPT, $this->stored($type, $id), "$tool wrote in a format its user may not use: " . $result->getMessage());
    $this->assertFalse($result->isSuccess(), (string) $result->getMessage());
    $this->assertStringContainsString('full_html', (string) $result->getMessage());
  }

  /**
   * A term's description keeps its format, so the user must have it.
   */
  public function testATermDescription(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Tag', 'description' => ['value' => '<p>Ours</p>', 'format' => 'full_html']]);
    $term->save();
    $tid = (int) $term->id();
    $this->assertRefused('mcp_structure_update_term', ['tid' => $tid, 'description' => self::SCRIPT], 'taxonomy_term', $tid);

    // The rest of the term is theirs to change, as on Drupal's form.
    $result = $this->runTool('mcp_structure_update_term', ['tid' => $tid, 'weight' => 3])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());

    $this->asEditor(['use text format full_html']);
    $result = $this->runTool('mcp_structure_update_term', ['tid' => $tid, 'description' => '<p>New</p>'])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
  }

  /**
   * A page's text, however the value is given.
   */
  public function testTheTextOfAPage(): void {
    $nid = (int) $this->page()->id();
    $given = ['value' => self::SCRIPT, 'format' => 'full_html'];
    // By number: this one passed the choice of the format.
    $result = $this->runTool('mcp_update_content', ['nid' => $nid, 'updates' => ['body' => ['1' => $given]]])->getResult();
    $this->assertDoesNotMatchRegularExpression('#script>","format":"full_html"#', $this->stored('node', $nid), (string) $result->getMessage());

    $nid = (int) $this->page()->id();
    $this->assertRefused('mcp_content_edit_text', ['nid' => $nid, 'field' => 'body', 'append' => self::SCRIPT], 'node', $nid);

    $result = $this->runTool('mcp_update_content', ['nid' => $nid, 'updates' => ['title' => 'New title']])->getResult();
    $this->assertTrue($result->isSuccess(), 'The title of a page with a full_html text could not be changed: ' . $result->getMessage());
  }

  /**
   * A new translation does not bring the format with a text of its own.
   */
  public function testANewTranslation(): void {
    $node = $this->page();
    $nid = (int) $node->id();
    $context = $this->container->get('mcp_tools.tool_call_context');
    // As a tool that hands the values on, saved through either language.
    foreach (['fr', 'en'] as $through) {
      $context->enter();
      try {
        $node->addTranslation('fr', ['title' => 'Page FR', 'body' => ['value' => self::SCRIPT, 'format' => 'full_html']]);
        $node->getTranslation($through)->save();
        $this->fail("A translation wrote in a format its user may not use, saved through $through.");
      }
      catch (EntityStorageException $e) {
        $this->assertStringContainsString('full_html', $e->getMessage());
      }
      finally {
        $context->leave();
      }
      $node = Node::load($nid);
      $node->hasTranslation('fr') && $node->removeTranslation('fr');
    }

    // The text as it is, in another language, is no text of theirs.
    $context->enter();
    try {
      $node->addTranslation('fr', ['title' => 'Page FR', 'body' => $node->get('body')->getValue()]);
      $node->save();
    }
    finally {
      $context->leave();
    }
    $this->assertStringContainsString('Page FR', $this->stored('node', $nid));
  }

  /**
   * A waiting draft with another full_html text keeps it, and is editable.
   */
  public function testADraftWithATextOfItsOwn(): void {
    $node = $this->page();
    $node->set('body', ['value' => '<p>Ours, newer</p>', 'format' => 'full_html']);
    $node->setNewRevision();
    $node->isDefaultRevision(FALSE);
    $node->save();
    $context = $this->container->get('mcp_tools.tool_call_context');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $draft = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $context->enter();
    try {
      $draft->setTitle('Draft title');
      $draft->setNewRevision();
      $draft->save();
      $this->assertStringContainsString('Draft title', $this->stored('node', $node->id()));

      $draft = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
      $draft->set('body', ['value' => self::SCRIPT, 'format' => 'full_html']);
      $this->expectExceptionMessage('full_html');
      $draft->save();
    }
    finally {
      $context->leave();
    }
  }

}
