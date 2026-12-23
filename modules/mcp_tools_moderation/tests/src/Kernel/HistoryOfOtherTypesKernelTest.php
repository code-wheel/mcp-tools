<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_moderation\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The log messages of a media item's history are for its history's readers.
 *
 * Only a node's were held back: a media item's, a block's and a term's went
 * to anyone who may see the item, though core keeps them for "view all
 * revisions" too (review of the audit fixes).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_moderation')]
final class HistoryOfOtherTypesKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'image', 'media', 'text', 'filter', 'workflows', 'content_moderation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_moderation',
  ];

  /**
   * A media item's log messages need "view all media revisions".
   */
  public function testAMediaItemsLogs(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'image', 'media', 'content_moderation', 'mcp_tools']);
    $type = $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'media', 'image');
    $this->createUser();
    $field = $type->getSource()->getConfiguration()['source_field'];
    $file = File::create(['uri' => 'public://logo.png', 'filename' => 'logo.png', 'status' => 1]);
    $file->save();
    $media = Media::create(['bundle' => 'image', 'name' => 'Logo', $field => ['target_id' => $file->id(), 'alt' => 'Logo'], 'moderation_state' => 'published', 'revision_log_message' => 'Legal asked us to swap it']);
    $media->save();
    $service = $this->container->get('mcp_tools_moderation.moderation');

    $this->setUpCurrentUser([], ['view media']);
    $history = $service->getModerationHistory('media', (int) $media->id());
    $this->assertTrue($history['success'], json_encode($history));
    $this->assertStringNotContainsString('Legal asked', json_encode($history), 'A media item\'s revision log went to one who may not see its revisions.');

    $this->setUpCurrentUser([], ['view media', 'view all media revisions']);
    $this->assertStringContainsString('Legal asked', json_encode($service->getModerationHistory('media', (int) $media->id())));
  }

}
