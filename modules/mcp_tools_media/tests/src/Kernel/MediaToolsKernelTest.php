<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_media\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\filter\Entity\FilterFormat;
use Drupal\editor\Entity\Editor;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\mcp_tools_media\Service\MediaService;
use Drupal\Tests\mcp_tools\Traits\ForeignToolTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The media tools on a real site: files, items and types, end to end.
 *
 * The module's unit tests run the service against mocks, so they hold what
 * the service asks of Drupal, not what Drupal then does. Here every tool's
 * service call runs against real files and entities.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_media')]
final class MediaToolsKernelTest extends KernelTestBase {

  use ForeignToolTestTrait;
  use MediaTypeCreationTrait;
  use UserCreationTrait;

  private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'image', 'media', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_media',
  ];

  /**
   * The source field of the image type.
   */
  private string $sourceField;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'image', 'media', 'mcp_tools']);
    $this->sourceField = $this->createMediaType('image', ['id' => 'image', 'label' => 'Image'])->getSource()->getConfiguration()['source_field'];
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * The service.
   */
  private function media(): MediaService {
    return $this->container->get('mcp_tools_media.media');
  }

  /**
   * An upload becomes a file, and the file becomes a media item.
   */
  public function testAnUploadBecomesAMediaItem(): void {
    $upload = $this->media()->uploadFile('A cat.png', self::PNG);
    $this->assertTrue($upload['success'], json_encode($upload));
    $file = File::load($upload['data']['fid']);
    $this->assertInstanceOf(File::class, $file);
    $this->assertSame('A_cat.png', $file->getFilename(), 'The file name keeps a character the tool says it replaces.');
    $this->assertSame('public://mcp-uploads/A_cat.png', $file->getFileUri());
    $this->assertSame(base64_decode(self::PNG), file_get_contents($file->getFileUri()));
    $this->assertSame((int) $this->container->get('current_user')->id(), (int) $file->getOwnerId());
    $this->assertTrue($file->isPermanent());

    $made = $this->media()->createMedia('image', 'A cat', ['target_id' => $file->id(), 'alt' => 'A cat on a wall']);
    $this->assertTrue($made['success'], json_encode($made));
    $media = Media::load($made['data']['mid']);
    $this->assertSame('A cat', $media->getName());
    $this->assertSame('A cat on a wall', $media->get($this->sourceField)->alt);
    $this->assertSame((int) $file->id(), (int) $media->get($this->sourceField)->target_id);
    $this->assertTrue($media->isPublished());
    $this->assertSame((int) $this->container->get('current_user')->id(), (int) $media->getOwnerId());

    $lines = implode("\n", $this->auditLines());
    $this->assertStringContainsString('upload_file on file', $lines);
    $this->assertStringContainsString('create_media on media', $lines);
  }

  /**
   * An upload stays, also when nothing Drupal knows of uses it.
   *
   * A page can show an uploaded file by its URL in its text, and Drupal
   * counts no use for that. An upload made temporary (as a form upload is)
   * was removed by cron after six hours, and such a page lost its image.
   */
  public function testAnUploadStaysThroughCron(): void {
    $upload = $this->media()->uploadFile('by-url.png', self::PNG);
    $this->assertTrue($upload['success'], json_encode($upload));

    // A day later.
    $this->container->get('database')->update('file_managed')->fields(['changed' => time() - 86400])->execute();
    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $this->container->get('module_handler')->invoke('file', 'cron');

    $this->container->get('entity_type.manager')->getStorage('file')->resetCache();
    $this->assertNotNull(File::load($upload['data']['fid']), 'An upload was removed by cron: a page that shows it by its URL has lost it.');
    $this->assertFileExists($upload['data']['uri']);
  }

  /**
   * A second upload of a name does not write over the first.
   */
  public function testTheSameNameTwice(): void {
    $first = $this->media()->uploadFile('same.png', self::PNG);
    $second = $this->media()->uploadFile('same.png', 'data:image/png;base64,' . self::PNG);
    $this->assertTrue($first['success'] && $second['success'], json_encode([$first, $second]));
    $this->assertNotSame($first['data']['uri'], $second['data']['uri']);
    $this->assertFileExists($first['data']['uri']);
    $this->assertFileExists($second['data']['uri']);
  }

  /**
   * What an upload refuses, and that a refusal leaves nothing behind.
   */
  public function testWhatAnUploadRefuses(): void {
    $refused = [
      'a folder outside the files' => ['x.png', self::PNG, '/etc'],
      'a folder that climbs out' => ['x.png', self::PNG, 'public://../private'],
      'another stream wrapper' => ['x.png', self::PNG, 'temporary://x'],
      'a PHP file' => ['shell.php', self::PNG, 'public://mcp-uploads'],
      'a PHP file in capitals' => ['shell.PHP', self::PNG, 'public://mcp-uploads'],
      'a dot file' => ['.htaccess', self::PNG, 'public://mcp-uploads'],
      'what is not base64' => ['x.png', '!!! not base64 !!!', 'public://mcp-uploads'],
    ];
    foreach ($refused as $what => [$name, $data, $directory]) {
      $result = $this->media()->uploadFile($name, $data, $directory);
      $this->assertFalse($result['success'], "An upload was taken: $what.");
    }
    $this->assertSame([], File::loadMultiple(), 'A refused upload left a file entity.');
    $this->assertSame([], glob('public://mcp-uploads/*') ?: [], 'A refused upload left a file on disk.');

    // A session that may only read uploads nothing.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $this->assertFalse($this->media()->uploadFile('x.png', self::PNG)['success']);
    $this->assertSame([], File::loadMultiple());
  }

  /**
   * A media item is not made of a file that is not there, or of no type.
   */
  public function testWhatCreatingAnItemRefuses(): void {
    $this->container->get('mcp_tools.tool_call_context')->enter();
    try {
      $noFile = $this->media()->createMedia('image', 'No file', ['target_id' => 9999, 'alt' => 'x']);
    }
    finally {
      $this->container->get('mcp_tools.tool_call_context')->leave();
    }
    $this->assertFalse($noFile['success'], 'A media item was made of a file that does not exist: ' . json_encode($noFile));
    $this->assertSame([], Media::loadMultiple());

    $noType = $this->media()->createMedia('nope', 'No type', 1);
    $this->assertFalse($noType['success']);
    $this->assertStringContainsString('mcp_list_media_types', $noType['error']);
  }

  /**
   * Where the tools follow entity access, a user's permissions decide.
   */
  public function testEntityAccessDecides(): void {
    $file = File::create(['uri' => 'public://owned.png']);
    file_put_contents('public://owned.png', base64_decode(self::PNG));
    $file->setPermanent();
    $file->save();
    $media = Media::create(['bundle' => 'image', 'name' => 'Not theirs', $this->sourceField => ['target_id' => $file->id(), 'alt' => 'x']]);
    $media->save();

    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media']);
    $this->assertFalse($this->media()->createMedia('image', 'May not', ['target_id' => $file->id(), 'alt' => 'x'])['success'], 'A user without "create media" made a media item.');
    $this->assertFalse($this->media()->deleteMedia((int) $media->id())['success'], 'A user without a delete permission deleted a media item.');
    $this->assertNotNull(Media::load($media->id()));
    $this->assertCount(1, Media::loadMultiple());

    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media', 'delete any media']);
    $this->assertTrue($this->media()->deleteMedia((int) $media->id())['success']);
    $this->assertNull(Media::load($media->id()));
  }

  /**
   * Deleting an item: it goes, an unknown one is said to be unknown.
   */
  public function testDeletingAnItem(): void {
    $media = Media::create(['bundle' => 'image', 'name' => 'Goes']);
    $media->save();
    $mid = (int) $media->id();

    $gone = $this->media()->deleteMedia($mid);
    $this->assertTrue($gone['success'], json_encode($gone));
    $this->assertSame('Goes', $gone['data']['name']);
    $this->assertNull(Media::load($mid));
    $this->assertStringContainsString('delete_media on media "' . $mid . '"', implode("\n", $this->auditLines()));

    $again = $this->media()->deleteMedia($mid);
    $this->assertFalse($again['success']);
    $this->assertStringContainsString('not found', $again['error']);

    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $kept = Media::create(['bundle' => 'image', 'name' => 'Stays']);
    $kept->save();
    $this->assertFalse($this->media()->deleteMedia((int) $kept->id())['success']);
    $this->assertNotNull(Media::load($kept->id()));
  }

  /**
   * A type: made as the form makes it, listed, kept while in use, deleted.
   */
  public function testATypeFromStartToEnd(): void {
    $made = $this->media()->createMediaType('document', 'Document', 'file');
    $this->assertTrue($made['success'], json_encode($made));
    $type = MediaType::load('document');
    $this->assertInstanceOf(MediaType::class, $type);
    $field = $made['data']['source_field'];
    $this->assertNotEmpty($field);
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('field_config')->load("media.document.$field"), 'The type has no source field.');
    $this->assertFalse($this->media()->createMediaType('document', 'Again', 'file')['success']);
    $this->assertFalse($this->media()->createMediaType('other', 'Other', 'no_such_source')['success']);
    $this->assertNull(MediaType::load('other'), 'A type with a source that does not exist was left half made.');

    $listed = $this->media()->listMediaTypes();
    $this->assertTrue($listed['success']);
    $ids = array_column($listed['data']['types'], 'id');
    sort($ids);
    $this->assertSame(['document', 'image'], $ids);
    $this->assertSame(2, $listed['data']['count']);
    $byId = array_column($listed['data']['types'], NULL, 'id');
    $this->assertSame('file', $byId['document']['source_plugin']);
    $this->assertSame($field, $byId['document']['source_field']);

    $item = Media::create(['bundle' => 'document', 'name' => 'A paper']);
    $item->save();
    $inUse = $this->media()->deleteMediaType('document');
    $this->assertFalse($inUse['success'], 'A media type was deleted while an item uses it.');
    $this->assertNotNull(MediaType::load('document'));

    $item->delete();
    $deleted = $this->media()->deleteMediaType('document');
    $this->assertTrue($deleted['success'], json_encode($deleted));
    $this->assertNull(MediaType::load('document'));
    $this->assertNull($this->container->get('entity_type.manager')->getStorage('field_config')->load("media.document.$field"));
    $this->assertFalse($this->media()->deleteMediaType('document')['success']);
  }

  /**
   * An upload is a file a media item holds, by one who may make media.
   *
   * A list of what not to take let .html, .svg and .js through: saved for
   * good in public:// and served from the site's own address, stored
   * script. And Drupal's access was never asked (audit of 1.0.0-beta43).
   */
  public function testAnUploadIsAMediaFileByOneWhoMayMakeMedia(): void {
    foreach (['page.html' => '<script>alert(1)</script>', 'icon.svg' => '<svg onload="alert(1)"/>', 'run.js' => 'alert(1)', 'no-extension' => 'x'] as $name => $content) {
      $result = $this->media()->uploadFile($name, base64_encode($content));
      $this->assertSame('INVALID_FILE_TYPE', $result['code'] ?? NULL, "$name was saved: " . json_encode($result));
    }
    $this->assertSame([], File::loadMultiple());
    $this->setUpCurrentUser([], ['access content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $refused = $this->media()->uploadFile('cat.png', self::PNG);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'A user who may make no media uploaded a file: ' . json_encode($refused));
  }

  /**
   * An image for a text, and core's document types, are uploaded too.
   *
   * Media alone left out the images a text editor takes, which the
   * text-loss hint sends here; and the list left out document and audio
   * types core's own fields take (review of the audit fixes).
   */
  public function testTheSitesOtherWaysToTakeAFile(): void {
    $this->enableModules(['editor', 'editor_test']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->assertTrue($this->media()->uploadFile('notes.rtf', base64_encode('{\\rtf1 x}'))['success'], 'A core document type was refused.');

    FilterFormat::create(['format' => 'rich', 'name' => 'Rich'])->save();
    Editor::create(['format' => 'rich', 'editor' => 'unicorn', 'image_upload' => ['status' => TRUE, 'scheme' => 'public', 'directory' => 'inline-images', 'max_size' => '', 'max_dimensions' => ['width' => NULL, 'height' => NULL]]])->save();
    $this->setUpCurrentUser([], ['access content', 'use text format rich']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $image = $this->media()->uploadFile('inline.png', self::PNG);
    $this->assertTrue($image['success'] ?? FALSE, 'An image for a text the user may write was refused: ' . json_encode($image));
    $pdf = $this->media()->uploadFile('report.pdf', base64_encode('%PDF-1.4'));
    $this->assertSame('ACCESS_DENIED', $pdf['code'] ?? NULL, 'A document went up by the way that takes images.');
  }

}
