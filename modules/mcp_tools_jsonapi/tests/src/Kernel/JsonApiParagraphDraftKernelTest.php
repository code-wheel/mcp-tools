<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_jsonapi\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A paragraph of a page with a draft is changed through the page.
 *
 * A paragraph's revisions belong to the page that holds it. With a draft
 * of the page waiting, the tool made a new paragraph revision of its own,
 * which no revision of the page points to: the change was lost, and the
 * answer said to publish it (local security review, 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_jsonapi')]
final class JsonApiParagraphDraftKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'serialization', 'jsonapi',
    'entity_reference_revisions', 'paragraphs', 'workflows', 'content_moderation', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_jsonapi',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists(Paragraph::class)) {
      $this->markTestSkipped('Needs paragraphs in the codebase (the test sites have it).');
    }
    parent::setUp();
    foreach (['user', 'node', 'paragraph', 'content_moderation_state'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools', 'mcp_tools_jsonapi']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    FieldStorageConfig::create(['field_name' => 'field_sections', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'paragraph'], 'cardinality' => -1])->save();
    FieldConfig::create(['field_name' => 'field_sections', 'entity_type' => 'node', 'bundle' => 'article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'paragraph', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'paragraph', 'bundle' => 'text_block'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools_jsonapi.settings')->set('allow_write_operations', TRUE)->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * With a draft of the page waiting, the change is refused with the way on.
   */
  public function testAParagraphOfAPageWithADraft(): void {
    $paragraph = Paragraph::create(['type' => 'text_block', 'field_text' => 'Live text']);
    $paragraph->save();
    $node = Node::create(['type' => 'article', 'title' => 'Page', 'field_sections' => [$paragraph], 'moderation_state' => 'published']);
    $node->save();
    $draft = $this->container->get('entity_type.manager')->getStorage('node')->createRevision($node, FALSE);
    $draft->setTitle('Page, draft');
    $draft->set('moderation_state', 'draft');
    $draft->save();

    $result = $this->container->get('mcp_tools_jsonapi.service')->updateEntity('paragraph', $paragraph->uuid(), ['field_text' => 'Tool text']);
    $this->assertFalse($result['success'], 'The change was saved where no revision of the page points: ' . json_encode($result));
    $this->assertStringContainsString('draft', (string) ($result['error'] ?? ''));
  }

  /**
   * Without a draft, it is changed in place, as before.
   */
  public function testAParagraphOfAPageWithoutADraft(): void {
    $paragraph = Paragraph::create(['type' => 'text_block', 'field_text' => 'Live text']);
    $paragraph->save();
    $node = Node::create(['type' => 'article', 'title' => 'Page', 'field_sections' => [$paragraph], 'moderation_state' => 'published']);
    $node->save();
    $result = $this->container->get('mcp_tools_jsonapi.service')->updateEntity('paragraph', $paragraph->uuid(), ['field_text' => 'Tool text']);
    $this->assertTrue($result['success'], json_encode($result));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $this->assertSame('Tool text', $storage->load($node->id())->get('field_sections')->entity->get('field_text')->value);
  }

}
