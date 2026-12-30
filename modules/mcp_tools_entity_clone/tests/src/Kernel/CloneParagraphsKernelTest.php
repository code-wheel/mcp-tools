<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_entity_clone\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A paragraph's copy belongs to the clone, named or not.
 *
 * A paragraph field named in the call refused the clone when a paragraph
 * was unpublished, while the same paragraphs in a field left out were
 * copied with no question: the check only refused, it kept nothing safe
 * (review of the audit fixes).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_entity_clone')]
final class CloneParagraphsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * Enables the contrib modules, where the site has them, and one type.
   */
  private function articlesWithContribModules(): void {
    foreach (['paragraphs', 'entity_reference_revisions', 'entity_clone'] as $module) {
      if (!$this->container->get('extension.list.module')->exists($module)) {
        $this->markTestSkipped("Needs $module in the codebase (the full test site has it).");
      }
    }
    $this->enableModules(['entity_reference_revisions', 'paragraphs', 'entity_clone', 'mcp_tools_entity_clone']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * An unpublished paragraph is copied with its host.
   */
  public function testAnUnpublishedParagraphIsCopied(): void {
    $this->articlesWithContribModules();
    ParagraphsType::create(['id' => 'part', 'label' => 'Part'])->save();
    FieldStorageConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'paragraph'], 'cardinality' => -1])->save();
    FieldConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Parts', 'settings' => ['handler' => 'default:paragraph']])->save();
    $this->createUser();
    $part = Paragraph::create(['type' => 'part', 'status' => 0]);
    $part->save();
    $shown = Paragraph::create(['type' => 'part', 'status' => 1]);
    $shown->save();
    $node = Node::create(['type' => 'article', 'title' => 'With a hidden part', 'status' => 1, 'field_parts' => [$part, $shown]]);
    $node->save();

    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneWithReferences('node', $node->id(), ['field_parts']);
    $this->assertTrue($result['success'] ?? FALSE, 'A clone was refused for a paragraph of its own: ' . json_encode($result));

    // The page is the draft. Its parts are as they were: unpublished with
    // it, they stayed away when a person published the page.
    $clones = array_filter(Node::loadMultiple(), static fn($n): bool => (int) $n->id() > (int) $node->id());
    $clone = reset($clones);
    $this->assertFalse($clone->isPublished());
    $this->assertSame([FALSE, TRUE], array_map(static fn($p): bool => $p->isPublished(), $clone->get('field_parts')->referencedEntities()));
  }

  /**
   * A field that keeps revisions may refer to pages, and not to parts.
   *
   * Their copies are pages: unpublished, and only for who may see them.
   */
  public function testAPageInARevisionsFieldIsAPage(): void {
    $this->articlesWithContribModules();
    FieldStorageConfig::create(['field_name' => 'field_pages', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_pages', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Pages'])->save();
    $page = Node::create(['type' => 'article', 'title' => 'Part of it', 'uid' => 1, 'status' => 1]);
    $page->save();
    $node = Node::create(['type' => 'article', 'title' => 'Source', 'uid' => 1, 'status' => 1, 'field_pages' => [$page]]);
    $node->save();
    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_entity_clone.entity_clone');
    $result = $service->cloneWithReferences('node', $node->id(), ['field_pages']);
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertFalse(Node::load($result['data']['cloned_references'][0]['clone_id'])->isPublished(), 'The copy of a referenced page went live.');

    $page->setUnpublished()->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $result = $service->cloneWithReferences('node', $node->id(), ['field_pages']);
    $this->assertFalse($result['success'], 'A page its user may not see was copied for them.');
  }

  /**
   * A plain reference to a paragraph is to a part of another page.
   */
  public function testAParagraphOfAnotherPage(): void {
    $this->articlesWithContribModules();
    ParagraphsType::create(['id' => 'part', 'label' => 'Part'])->save();
    FieldStorageConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'paragraph']])->save();
    FieldConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Parts', 'settings' => ['handler' => 'default:paragraph']])->save();
    FieldStorageConfig::create(['field_name' => 'field_quote', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'paragraph']])->save();
    FieldConfig::create(['field_name' => 'field_quote', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Quote'])->save();
    $part = Paragraph::create(['type' => 'part', 'status' => 1]);
    $owner = Node::create(['type' => 'article', 'title' => 'Owner', 'uid' => 1, 'status' => 0, 'field_parts' => [$part]]);
    $owner->save();
    $node = Node::create(['type' => 'article', 'title' => 'Source', 'uid' => 1, 'status' => 1, 'field_quote' => [$part]]);
    $node->save();
    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneWithReferences('node', $node->id(), ['field_quote']);
    $this->assertFalse($result['success'], 'A part of a page its user may not see was copied for them.');
    $this->assertStringContainsString('field_quote', $result['error']);
  }

}
