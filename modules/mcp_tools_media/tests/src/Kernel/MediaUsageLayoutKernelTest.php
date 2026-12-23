<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_media\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A media item in a block of a page's layout is used by that page.
 *
 * Layout Builder keeps such a block as a block of its own and knows which
 * page it is on. The use was reported as the block, by the block's name,
 * which is no place a person can go to.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_media')]
final class MediaUsageLayoutKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'image', 'node', 'media', 'dblog', 'update',
    'block', 'block_content', 'layout_discovery', 'layout_builder', 'tool', 'mcp_tools', 'mcp_tools_media',
  ];

  /**
   * The block is the page's, and a block on no page is itself.
   */
  public function testABlockOfAPagesLayout(): void {
    foreach (['user', 'file', 'media', 'node', 'block_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('layout_builder', ['inline_block_usage']);
    $this->installConfig(['system', 'field', 'filter', 'image', 'node', 'media', 'mcp_tools']);
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    BlockContentType::create(['id' => 'banner', 'label' => 'Banner'])->save();
    FieldStorageConfig::create(['field_name' => 'field_item', 'entity_type' => 'block_content', 'type' => 'entity_reference', 'settings' => ['target_type' => 'media']])->save();
    FieldConfig::create(['field_name' => 'field_item', 'entity_type' => 'block_content', 'bundle' => 'banner', 'label' => 'Item'])->save();
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $media = Media::create(['bundle' => 'image', 'name' => 'On a banner']);
    $media->save();
    $node = Node::create(['type' => 'page', 'title' => 'A page with a layout', 'status' => 1]);
    $node->save();
    $inline = BlockContent::create(['type' => 'banner', 'info' => 'Banner block', 'reusable' => FALSE, 'field_item' => $media->id()]);
    $inline->save();
    $this->container->get('inline_block.usage')->addUsage($inline->id(), $node);
    $library = BlockContent::create(['type' => 'banner', 'info' => 'A block of the library', 'reusable' => TRUE, 'field_item' => $media->id()]);
    $library->save();

    $usage = $this->container->get('mcp_tools_media.media')->usedBy($media);
    $this->assertSame(2, $usage['count'], json_encode($usage));
    $byType = array_column($usage['items'], NULL, 'entity_type');
    $this->assertArrayHasKey('node', $byType, 'A block of a page\'s layout is reported as the block, not as the page: ' . json_encode($usage['items']));
    $this->assertSame('A page with a layout', $byType['node']['label']);
    $this->assertSame('A block of the library', $byType['block_content']['label']);
  }

}
