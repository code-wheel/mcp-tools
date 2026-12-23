<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_media\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Deleting a media item says where the item is used.
 *
 * Drupal deletes a media item that pages use and says nothing: the pages
 * then show nothing in its place. The tool did the same, and the question
 * before the delete named only the tool. Now the person who is asked sees
 * what uses the item, and the answer says it too.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_media')]
final class MediaUsageKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'image', 'node', 'media', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_media',
  ];

  /**
   * The media item pages use, and one nothing uses.
   */
  private Media $used;
  private Media $unused;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'image', 'node', 'media', 'mcp_tools']);
    $this->createMediaType('image', ['id' => 'image', 'label' => 'Image']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_picture', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'media']])->save();
    FieldConfig::create(['field_name' => 'field_picture', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Picture'])->save();
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Text'])->save();

    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write'])
      ->set('access.read_only_mode', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $this->used = Media::create(['bundle' => 'image', 'name' => 'The harbour']);
    $this->used->save();
    $this->unused = Media::create(['bundle' => 'image', 'name' => 'Nobody wants this']);
    $this->unused->save();
    Node::create(['type' => 'page', 'title' => 'Front page', 'status' => 1, 'field_picture' => $this->used->id()])->save();
    Node::create([
      'type' => 'page',
      'title' => 'About the town',
      'status' => 1,
      'field_text' => ['value' => '<p>Look:</p><drupal-media data-entity-type="media" data-entity-uuid="' . $this->used->uuid() . '"></drupal-media>', 'format' => 'plain_text'],
    ])->save();
    Node::create(['type' => 'page', 'title' => 'A draft nobody published', 'status' => 0, 'field_picture' => $this->used->id()])->save();
    Node::create(['type' => 'page', 'title' => 'Unrelated', 'status' => 1])->save();
  }

  /**
   * Also counted: an embed in a short text field, and a use only in a draft.
   *
   * A draft that waits goes live later with a hole in it, so the person
   * who deletes the item is told of it, and that it is a draft.
   */
  public function testAShortTextFieldAndADraft(): void {
    FieldStorageConfig::create(['field_name' => 'field_teaser', 'entity_type' => 'node', 'type' => 'text'])->save();
    FieldConfig::create(['field_name' => 'field_teaser', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Teaser'])->save();
    $other = Media::create(['bundle' => 'image', 'name' => 'The lighthouse']);
    $other->save();
    Node::create([
      'type' => 'page',
      'title' => 'Short text',
      'status' => 1,
      'field_teaser' => ['value' => '<drupal-media data-entity-uuid="' . $other->uuid() . '"></drupal-media>', 'format' => 'plain_text'],
    ])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Live without it', 'status' => 1]);
    $node->save();
    $node->setTitle('Draft with it');
    $node->set('field_picture', $other->id());
    $node->setNewRevision(TRUE);
    $node->isDefaultRevision(FALSE);
    $node->save();

    $usage = $this->container->get('mcp_tools_media.media')->usedBy($other);
    $this->assertSame(2, $usage['count'], 'Not counted: an embed in a short text field, or a use in a draft that waits. ' . json_encode($usage));
    $byField = array_column($usage['items'], NULL, 'field');
    $this->assertArrayHasKey('field_teaser', $byField);
    $this->assertFalse($byField['field_teaser']['draft']);
    $this->assertTrue($byField['field_picture']['draft'], 'A use only in a draft is not said to be one.');
    $this->assertSame('Draft with it', $byField['field_picture']['label']);
  }

  /**
   * The question before the delete names what uses the item.
   */
  public function testTheQuestionSaysWhereItIsUsed(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_delete_media');
    $reason = $tool->reasonToAsk(['mid' => (int) $this->used->id()]);
    $this->assertIsString($reason, 'The question before deleting a media item that pages use says nothing of them.');
    $this->assertStringContainsString('The harbour', $reason);
    $this->assertStringContainsString('3', $reason);
    $this->assertStringContainsString('Front page', $reason);
    $this->assertStringContainsString('About the town', $reason);

    // An item nothing uses gets the plain question every destructive tool
    // gets.
    $this->assertNull($tool->reasonToAsk(['mid' => (int) $this->unused->id()]));
    $this->assertNull($tool->reasonToAsk(['mid' => 99999]));
  }

  /**
   * The answer of the delete says what was left without its item.
   */
  public function testTheAnswerSaysWhereItWasUsed(): void {
    $service = $this->container->get('mcp_tools_media.media');
    $result = $service->deleteMedia((int) $this->used->id());
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame(3, $result['data']['used_by_count'] ?? NULL, 'The answer does not count what used the item: ' . json_encode($result['data']));
    $titles = array_column($result['data']['used_by'], 'label');
    sort($titles);
    $this->assertSame(['A draft nobody published', 'About the town', 'Front page'], $titles);
    $this->assertSame(['node'], array_values(array_unique(array_column($result['data']['used_by'], 'entity_type'))));
    $this->assertStringContainsString('3', $result['data']['message']);

    $plain = $service->deleteMedia((int) $this->unused->id());
    $this->assertTrue($plain['success']);
    $this->assertSame(0, $plain['data']['used_by_count']);
    $this->assertSame([], $plain['data']['used_by']);
  }

  /**
   * A user is not told the title of content they may not see.
   */
  public function testTitlesOnlyOfWhatTheUserMaySee(): void {
    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media', 'delete any media', 'access content']);
    $result = $this->container->get('mcp_tools_media.media')->deleteMedia((int) $this->used->id());
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame(3, $result['data']['used_by_count']);
    $this->assertStringNotContainsString('A draft nobody published', json_encode($result));
    $this->assertStringContainsString('Front page', json_encode($result));
    // Content the user may not see is counted and not listed: its id and
    // its field would say that it is there.
    $this->assertCount(2, $result['data']['used_by'], 'Content the user may not see is listed by its id: ' . json_encode($result['data']['used_by']));
    $this->assertStringContainsString('1 of them you may not see', $result['data']['message']);
  }

  /**
   * A user who may not delete the item learns nothing from the question.
   *
   * The question is made before the call is let in. It named the item and
   * the content that uses it to a session that the delete then refused.
   */
  public function testTheQuestionTellsNothingToWhoMayNotDelete(): void {
    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $this->setUpCurrentUser([], ['mcp_tools use media', 'access content']);
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_delete_media');
    $this->assertNull($tool->reasonToAsk(['mid' => (int) $this->used->id()]), 'The question names a media item and its pages to a user who may not delete it.');

    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media', 'delete any media', 'access content']);
    $reason = (string) $tool->reasonToAsk(['mid' => (int) $this->used->id()]);
    $this->assertStringContainsString('Front page', $reason);
    $this->assertStringNotContainsString('A draft nobody published', $reason);
    $this->assertStringNotContainsString('node 3', $reason, 'The question names content the user may not see by its id.');
  }

  /**
   * Live in one field and in a draft in another: it is live, not a draft.
   */
  public function testLiveInOneFieldAndADraftInAnother(): void {
    $other = Media::create(['bundle' => 'image', 'name' => 'The pier']);
    $other->save();
    $node = Node::create([
      'type' => 'page',
      'title' => 'Both',
      'status' => 1,
      'field_text' => ['value' => '<drupal-media data-entity-uuid="' . $other->uuid() . '"></drupal-media>', 'format' => 'plain_text'],
    ]);
    $node->save();
    $node->set('field_picture', $other->id());
    $node->setNewRevision(TRUE);
    $node->isDefaultRevision(FALSE);
    $node->save();

    $usage = $this->container->get('mcp_tools_media.media')->usedBy($other);
    $this->assertSame(1, $usage['count']);
    $this->assertFalse($usage['items'][0]['draft'], 'A page that shows the item live is said to use it only in a draft.');
  }

  /**
   * A draft in one language under a newer revision of another language.
   *
   * The newest revision of the page is the German draft, and it holds the
   * English text as it is live: without the item. The English draft that
   * uses the item is an older revision, and still waits.
   */
  public function testADraftUnderAnotherLanguagesNewerRevision(): void {
    $this->enableModules(['language', 'content_translation']);
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $other = Media::create(['bundle' => 'image', 'name' => 'The bridge']);
    $other->save();

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = Node::create(['type' => 'page', 'title' => 'English, live', 'status' => 1, 'langcode' => 'en']);
    $node->save();
    $node->addTranslation('de', ['title' => 'Deutsch, live', 'status' => 1])->save();
    $storage->resetCache();
    $english = $storage->createRevision($storage->load($node->id()), FALSE);
    $english->setTitle('English, a draft with the item');
    $english->set('field_picture', $other->id());
    $english->save();
    $storage->resetCache();
    $german = $storage->createRevision($storage->load($node->id())->getTranslation('de'), FALSE);
    $german->setTitle('Deutsch, ein Entwurf');
    $german->save();
    $storage->resetCache();
    $newest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
    $this->assertSame((int) $german->getRevisionId(), (int) $newest->getRevisionId());
    $this->assertTrue($newest->getTranslation('en')->get('field_picture')->isEmpty(), 'The newest revision holds the English draft: this test no longer shows what it is for.');

    $usage = $this->container->get('mcp_tools_media.media')->usedBy($other);
    $this->assertSame(1, $usage['count'], 'An English draft that uses the item was not found under a newer German revision: ' . json_encode($usage));
    $this->assertTrue($usage['items'][0]['draft']);
  }

  /**
   * An item very much is in use by does not load every page that uses it.
   */
  public function testMuchUseIsCappedNotLoaded(): void {
    $other = Media::create(['bundle' => 'image', 'name' => 'The logo']);
    $other->save();
    for ($n = 0; $n < 30; $n++) {
      Node::create(['type' => 'page', 'title' => "Page $n", 'status' => 1, 'field_picture' => $other->id()])->save();
    }
    $service = $this->container->get('mcp_tools_media.media');
    $this->assertLessThanOrEqual(1000, WhereUsed::CAP, 'Nothing caps how much content is loaded to say where an item is used.');
    $usage = $service->usedBy($other, 5);
    $this->assertSame(30, $usage['count']);
    $this->assertFalse($usage['capped']);
    $this->assertCount(5, $usage['items']);
  }

}
