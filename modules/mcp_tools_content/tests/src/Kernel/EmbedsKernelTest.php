<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * Media and links in text, as the editor puts them (editor lead 4).
 *
 * A model guessed the markup of a media embed and wrote links to content
 * by hand; a wrong uuid or a node that is not there showed as a broken
 * embed or link, and nothing said so. The embed tool gives the markup of
 * one item the user may see, and says whether a format shows it; a save
 * names an embed or a link that leads nowhere.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class EmbedsKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'file', 'image', 'media',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'file', 'media'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'file', 'image', 'media', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // Drupal 10's node module brings a body storage; 11 and 12 do not.
    if (FieldStorageConfig::loadByName('node', 'body') === NULL) {
      FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    }
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Body'])->save();
    FilterFormat::create(['format' => 'plain', 'name' => 'Plain', 'filters' => []])->save();
    FilterFormat::create([
      'format' => 'with_media',
      'name' => 'With media',
      'filters' => ['media_embed' => ['status' => TRUE, 'settings' => ['default_view_mode' => 'default', 'allowed_view_modes' => [], 'allowed_media_types' => []]]],
    ])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->runTool($id, $input);
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * The markup of a media item and of a link, and what a format shows.
   */
  public function testTheMarkupOfAnItem(): void {
    $type = $this->createMediaType('file');
    file_put_contents('public://guide.txt', 'x');
    $file = File::create(['uri' => 'public://guide.txt']);
    $file->save();
    $media = Media::create(['bundle' => $type->id(), 'name' => 'Guide', $type->getSource()->getSourceFieldDefinition($type)->getName() => $file->id()]);
    $media->save();

    [$ok, $message, $data] = $this->call('mcp_content_embed_markup', ['entity_type' => 'media', 'id' => (int) $media->id(), 'format' => 'plain']);
    $this->assertTrue($ok, $message);
    $this->assertSame('<drupal-media data-entity-type="media" data-entity-uuid="' . $media->uuid() . '"></drupal-media>', $data['markup']);
    $this->assertStringContainsString("'plain'", $message, 'A format that does not show the embed was not said.');

    [$ok, $message] = $this->call('mcp_content_embed_markup', ['entity_type' => 'media', 'id' => (int) $media->id(), 'format' => 'with_media']);
    $this->assertTrue($ok, $message);
    $this->assertStringNotContainsString('does not show', $message);

    $node = Node::create(['type' => 'page', 'title' => 'Opening hours']);
    $node->save();
    [$ok, $message, $data] = $this->call('mcp_content_embed_markup', ['entity_type' => 'node', 'id' => (int) $node->id()]);
    $this->assertTrue($ok, $message);
    $this->assertSame('<a href="/node/' . $node->id() . '">Opening hours</a>', $data['markup']);

    // An item that is not there, or one the user may not see, gives none.
    [$ok] = $this->call('mcp_content_embed_markup', ['entity_type' => 'node', 'id' => 999]);
    $this->assertFalse($ok);
    $hidden = Node::create(['type' => 'page', 'title' => 'Hidden', 'status' => 0]);
    $hidden->save();
    $this->setUpCurrentUser([], ['mcp_tools use content', 'access content']);
    [$ok, $said] = $this->call('mcp_content_embed_markup', ['entity_type' => 'node', 'id' => (int) $hidden->id()]);
    $this->assertFalse($ok, 'The markup of content the user may not see was given.');
    $this->assertStringNotContainsString("'mcp_tools use", $said, 'The tool itself has to refuse, not its permission.');
  }

  /**
   * A save names an embed or a link that leads nowhere.
   */
  public function testASaveNamesWhatLeadsNowhere(): void {
    $content = $this->container->get('mcp_tools_content.content');
    $result = $content->createContent('page', 'With broken parts', [
      'body' => ['value' => '<p><a href="/node/4242">Gone</a></p><drupal-media data-entity-type="media" data-entity-uuid="00000000-0000-0000-0000-000000000000"></drupal-media>', 'format' => 'with_media'],
    ]);
    $message = (string) ($result['data']['message'] ?? $result['error'] ?? '');
    $this->assertStringContainsString('/node/4242', $message, 'A link to content that is not there was not said.');
    $this->assertStringContainsString('00000000-0000-0000-0000-000000000000', $message, 'An embed of media that is not there was not said.');
  }

}
