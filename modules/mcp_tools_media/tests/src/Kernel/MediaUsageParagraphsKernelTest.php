<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_media\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A media item in a paragraph is used by the page the paragraph is on.
 *
 * And only while the page holds the paragraph: one that was taken off its
 * page stays in the database, and is no use of the item.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_media')]
final class MediaUsageParagraphsKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'image', 'node', 'media', 'dblog', 'update',
    'entity_reference_revisions', 'paragraphs', 'tool', 'mcp_tools', 'mcp_tools_media',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'file', 'media', 'node', 'paragraph'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'image', 'node', 'media', 'mcp_tools']);
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'picture', 'label' => 'Picture'])->save();
    FieldStorageConfig::create(['field_name' => 'field_item', 'entity_type' => 'paragraph', 'type' => 'entity_reference', 'settings' => ['target_type' => 'media']])->save();
    FieldConfig::create(['field_name' => 'field_item', 'entity_type' => 'paragraph', 'bundle' => 'picture', 'label' => 'Item'])->save();
    FieldStorageConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'cardinality' => -1, 'settings' => ['target_type' => 'paragraph']])->save();
    FieldConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Parts'])->save();
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * A field of another type that points at media is a use too.
   *
   * Only core's reference field type was asked. A field of Entity Reference
   * Revisions can point at media as well, and so can any field type whose
   * storage names media as what it points at.
   */
  public function testAReferenceFieldOfAnotherType(): void {
    FieldStorageConfig::create(['field_name' => 'field_pinned', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'media']])->save();
    FieldConfig::create(['field_name' => 'field_pinned', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Pinned'])->save();
    $media = Media::create(['bundle' => 'image', 'name' => 'Pinned to a revision']);
    $media->save();
    $node = Node::create(['type' => 'page', 'title' => 'Pins an item', 'status' => 1, 'field_pinned' => ['target_id' => $media->id(), 'target_revision_id' => $media->getRevisionId()]]);
    $node->save();

    $usage = $this->container->get('mcp_tools_media.media')->usedBy($media);
    $this->assertSame(1, $usage['count'], 'A reference field of another type than core\'s is not asked: ' . json_encode($usage));
    $this->assertSame('field_pinned', $usage['items'][0]['field']);
    $this->assertSame('Pins an item', $usage['items'][0]['label']);
  }

  /**
   * On its page it is the page's use; taken off the page it is none.
   */
  public function testThePageNotTheParagraph(): void {
    $media = Media::create(['bundle' => 'image', 'name' => 'In a paragraph']);
    $media->save();
    $paragraph = Paragraph::create(['type' => 'picture', 'field_item' => $media->id()]);
    $paragraph->save();
    $node = Node::create(['type' => 'page', 'title' => 'A page of parts', 'status' => 1, 'field_parts' => [$paragraph]]);
    $node->save();

    $service = $this->container->get('mcp_tools_media.media');
    $usage = $service->usedBy($media);
    $this->assertSame(1, $usage['count'], json_encode($usage));
    $this->assertSame(['node', (int) $node->id(), 'A page of parts'], [$usage['items'][0]['entity_type'], (int) $usage['items'][0]['id'], $usage['items'][0]['label']]);
    $this->assertFalse($usage['items'][0]['draft']);

    // The paragraph comes off the page. It stays in the database.
    $node->set('field_parts', []);
    $node->setNewRevision(TRUE);
    $node->save();
    $this->assertNotNull(Paragraph::load($paragraph->id()), 'The paragraph went with its page: this test no longer shows what it is for.');
    $this->container->get('entity_type.manager')->getStorage('paragraph')->resetCache();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $usage = $service->usedBy($media);
    $this->assertSame(0, $usage['count'], 'A paragraph that is on no page any more counts as a use: ' . json_encode($usage));
  }

}
