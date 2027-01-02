<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_media\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An upload does not go into a folder Drupal writes itself.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_media')]
final class UploadDirectoryKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'image', 'media', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_media'];

  /**
   * Image styles, aggregates and compiled PHP are Drupal's.
   */
  public function testTheFoldersDrupalWritesAreRefused(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_media.media');

    foreach (['public://styles/large/public', 'public://css', 'public://js', 'public://php/twig', 'public://translations', 'public://config_abc/sync', 'public:////Styles', 'private://php'] as $directory) {
      $result = $service->uploadFile('a.txt', base64_encode('x'), $directory);
      $this->assertFalse($result['success'], "Saved into $directory.");
    }
    $this->assertSame([], File::loadMultiple());
    // A folder of that name further down is the site's own.
    $this->assertTrue($service->uploadFile('a.txt', base64_encode('x'), 'public://docs/css')['success']);
  }

}
