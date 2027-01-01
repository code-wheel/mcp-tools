<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A type whose only items are in the trash is still a type in use.
 *
 * The Trash module hides its items from every query. The tools that delete
 * a content type or a media type counted the items of the type that way,
 * found none, and deleted the type from under what a person could still
 * restore. In config-only mode the trash counted since 1.0.0-beta36; on
 * every other site it did not.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class TypeDeleteWithTrashKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'image', 'node', 'media', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure', 'mcp_tools_media', 'trash',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'media', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => [], 'media' => []])->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.config_only_mode', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * A content type with a node in the trash is not deleted, with force too.
   */
  #[IgnoreDeprecations]
  public function testAContentTypeWithTrashedNodes(): void {
    $node = Node::create(['type' => 'page', 'title' => 'In the trash']);
    $node->save();
    $node->delete();
    $visible = (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, $visible, 'The node is not in the trash, or the trash does not hide it.');

    $service = $this->container->get('mcp_tools_structure.content_type');
    foreach ([FALSE, TRUE] as $force) {
      $result = $service->deleteContentType('page', $force);
      $this->assertFalse($result['success'], 'A content type was deleted from under a node in the trash' . ($force ? ', with force.' : '.'));
      $this->assertStringContainsString('trash', $result['error']);
      $this->assertNotNull(NodeType::load('page'));
    }
  }

  /**
   * With the trash on, force moves the nodes there, and the type stays.
   *
   * Deleting a node with the Trash module on puts it in the trash. A forced
   * delete of the type did that to every node and then deleted the type.
   */
  #[IgnoreDeprecations]
  public function testForceWithTheTrashOn(): void {
    foreach (['One', 'Two'] as $title) {
      Node::create(['type' => 'page', 'title' => $title])->save();
    }
    $result = $this->container->get('mcp_tools_structure.content_type')->deleteContentType('page', TRUE);
    $this->assertNotNull(NodeType::load('page'), 'The type was deleted from under the nodes its own delete put in the trash: ' . json_encode($result));
    $this->assertStringContainsString('trash', json_encode($result));
    $this->assertStringNotContainsString('deleted successfully', json_encode($result));
  }

  /**
   * A media type with an item in the trash is not deleted.
   */
  #[IgnoreDeprecations]
  public function testAMediaTypeWithTrashedMedia(): void {
    $media = Media::create(['bundle' => 'document', 'name' => 'In the trash']);
    $media->save();
    $media->delete();
    $visible = (int) $this->container->get('entity_type.manager')->getStorage('media')->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, $visible, 'The media item is not in the trash, or the trash does not hide it.');

    $result = $this->container->get('mcp_tools_media.media')->deleteMediaType('document');
    $this->assertFalse($result['success'], 'A media type was deleted from under an item in the trash.');
    $this->assertStringContainsString('trash', $result['error']);
    $this->assertNotNull(MediaType::load('document'));
  }

}
