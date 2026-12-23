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
   * An unpublished paragraph is copied with its host.
   */
  public function testAnUnpublishedParagraphIsCopied(): void {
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
    ParagraphsType::create(['id' => 'part', 'label' => 'Part'])->save();
    FieldStorageConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'paragraph'], 'cardinality' => -1])->save();
    FieldConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Parts', 'settings' => ['handler' => 'default:paragraph']])->save();
    $this->createUser();
    $part = Paragraph::create(['type' => 'part', 'status' => 0]);
    $part->save();
    $node = Node::create(['type' => 'article', 'title' => 'With a hidden part', 'status' => 1, 'field_parts' => [$part]]);
    $node->save();

    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneWithReferences('node', $node->id(), ['field_parts']);
    $this->assertTrue($result['success'] ?? FALSE, 'A clone was refused for a paragraph of its own: ' . json_encode($result));
  }

}
