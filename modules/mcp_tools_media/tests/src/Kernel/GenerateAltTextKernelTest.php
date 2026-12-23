<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_media\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\Tests\mcp_tools\Traits\SdkSuspensionTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\CreateSamplingMessageRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

/**
 * Alt text generation via MCP sampling (the client's own model).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_media')]
class GenerateAltTextKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use MediaTypeCreationTrait;
  use SdkSuspensionTrait;
  use UserCreationTrait;

  /**
   * A 1x1 transparent PNG.
   */
  protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'file',
    'image',
    'media',
    'dblog',
    'update',
    'tool',
    'mcp_tools',
    'mcp_tools_media',
  ];

  /**
   * The image media entity under test.
   */
  protected Media $media;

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

    $mediaType = $this->createMediaType('image', ['id' => 'image']);
    $sourceField = $mediaType->getSource()->getConfiguration()['source_field'];

    file_put_contents('public://alt-test.png', base64_decode(self::PNG));
    $file = File::create(['uri' => 'public://alt-test.png']);
    $file->setPermanent();
    $file->save();

    $this->media = Media::create([
      'bundle' => 'image',
      'name' => 'Test image',
      $sourceField => ['target_id' => $file->id(), 'alt' => ''],
    ]);
    $this->media->save();

    // Writing alt text is an update of the media item (tools follow entity
    // access).
    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media', 'update any media']);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write'])
      ->set('access.read_only_mode', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Builds the handler under test.
   */
  protected function buildHandler(): ToolApiCallToolHandler {
    return new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      FALSE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      NULL,
      $this->container->get('mcp_tools.client_bridge'),
    );
  }

  /**
   * Calls the tool as a client that can sample, and answers its question.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   * @param string $description
   *   What the client's model says of the image.
   *
   * @return array{0: \Mcp\Schema\JsonRpc\Response, 1: object|null}
   *   The answer of the call, and the sampling request if one was made.
   */
  protected function callWithSampling(array $arguments, string $description): array {
    $handler = $this->buildHandler();

    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnCallback(
      static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities'
        ? ['sampling' => []]
        : $default,
    );
    $session->method('getId')->willReturn(Uuid::v4());

    $request = (new CallToolRequest('mcp_generate_alt_text', $arguments))->withId(1);

    $fiber = new \Fiber(static fn() => $handler->handle($request, $session));
    $value = $fiber->start();
    $sampling = NULL;
    while (!$fiber->isTerminated()) {
      if ($this->suspendedRequest($value) instanceof CreateSamplingMessageRequest) {
        $sampling = $this->suspendedRequest($value);
        $value = $fiber->resume(new Response(1, [
          'role' => 'assistant',
          'model' => 'client-model',
          'content' => ['type' => 'text', 'text' => $description],
        ]));
        continue;
      }
      $value = $fiber->resume();
    }
    return [$fiber->getReturn(), $sampling];
  }

  /**
   * With a draft waiting, the alt text goes on the draft and stays a draft.
   *
   * What is live is not changed by it, and the draft is not buried.
   */
  public function testADraftThatWaits(): void {
    $this->enableModules(['workflows', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['content_moderation']);
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'media', 'image');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $first = $storage->load($this->media->id());
    $sourceField = $first->getSource()->getConfiguration()['source_field'];
    $media = Media::create([
      'bundle' => 'image',
      'name' => 'Live name',
      $sourceField => ['target_id' => $first->get($sourceField)->target_id, 'alt' => ''],
      'moderation_state' => 'published',
    ]);
    $media->save();
    $media->setName('Draft name');
    $media->set('moderation_state', 'draft');
    $media->setNewRevision(TRUE);
    $media->save();
    $draftId = (int) $media->getRevisionId();

    [$response] = $this->callWithSampling(['mid' => (int) $media->id()], 'A pixel, described for the draft.');
    $this->assertTrue($response->result->structuredContent['success'] ?? FALSE, json_encode($response->result->structuredContent));

    $storage->resetCache();
    $live = $storage->load($media->id());
    $this->assertSame('Live name', $live->getName());
    $this->assertSame('', (string) $live->get($sourceField)->alt, 'The alt text of a waiting draft went live.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($media->id()));
    $this->assertGreaterThan($draftId, (int) $newest->getRevisionId());
    $this->assertSame('Draft name', $newest->getName(), 'The waiting draft was buried under the alt text.');
    $this->assertSame('A pixel, described for the draft.', $newest->get($sourceField)->alt);
    $this->assertSame('draft', $newest->get('moderation_state')->value);
  }

  /**
   * A user who may only make drafts gets a draft, and is told so.
   *
   * On a published item, keeping "published" is not theirs. The alt text
   * becomes a draft for a person to publish, and the answer does not read
   * as if it were live.
   */
  public function testAUserWhoMayOnlyMakeDrafts(): void {
    $this->enableModules(['workflows', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['content_moderation']);
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'media', 'image');
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $first = $storage->load($this->media->id());
    $sourceField = $first->getSource()->getConfiguration()['source_field'];
    $media = Media::create([
      'bundle' => 'image',
      'name' => 'Published',
      $sourceField => ['target_id' => $first->get($sourceField)->target_id, 'alt' => ''],
      'moderation_state' => 'published',
    ]);
    $media->save();
    $this->setUpCurrentUser([], [
      'mcp_tools use media', 'view media', 'update any media', 'view any unpublished content', 'view latest version',
      'use editorial transition create_new_draft',
    ]);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    [$response] = $this->callWithSampling(['mid' => (int) $media->id()], 'Described by one who may only draft.');
    $answer = $response->result->structuredContent;
    $this->assertTrue($answer['success'] ?? FALSE, json_encode($answer));
    $this->assertStringContainsString('not live', $answer['data']['message'], 'The answer reads as if the alt text were live.');

    $storage->resetCache();
    $this->assertSame('', (string) $storage->load($media->id())->get($sourceField)->alt, 'A user who may only make drafts changed what is live.');
    $newest = $storage->loadRevision($storage->getLatestRevisionId($media->id()));
    $this->assertSame('draft', $newest->get('moderation_state')->value);
    $this->assertSame('Described by one who may only draft.', $newest->get($sourceField)->alt);
  }

  /**
   * On a translated site each language has its own alt text.
   *
   * The tool wrote the source language's and had no way to another: an
   * image translated into German kept an empty German alt text.
   */
  public function testALanguageOfItsOwn(): void {
    $this->enableModules(['language', 'content_translation']);
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('de')->save();
    $this->container->get('content_translation.manager')->setEnabled('media', 'image', TRUE);
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $media = $storage->load($this->media->id());
    $sourceField = $media->getSource()->getConfiguration()['source_field'];
    $media->addTranslation('de', ['name' => 'Testbild', $sourceField => ['target_id' => $media->get($sourceField)->target_id, 'alt' => '']])->save();
    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media', 'update any media']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    [$response] = $this->callWithSampling(['mid' => (int) $media->id(), 'langcode' => 'de'], 'Ein winziges durchsichtiges Pixel.');
    $this->assertTrue($response->result->structuredContent['success'] ?? FALSE, json_encode($response->result->structuredContent));
    $this->assertSame('de', $response->result->structuredContent['data']['language'] ?? NULL);
    $storage->resetCache();
    $reloaded = $storage->load($media->id());
    $this->assertSame('Ein winziges durchsichtiges Pixel.', $reloaded->getTranslation('de')->get($sourceField)->alt);
    $this->assertSame('', (string) $reloaded->getUntranslated()->get($sourceField)->alt, 'The alt text of the source language was changed with the German one.');

    // The audit line says which language.
    $lines = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools')->execute()->fetchCol();
    $this->assertStringContainsString('"language":"de"', implode("\n", array_map(static fn(string $v): string => implode(' ', array_map('strval', (array) unserialize($v, ['allowed_classes' => FALSE]))), $lines)));

    // Where the image field is one for every language, a language's own
    // alt text cannot be written: refused, and the model is not asked.
    $this->container->get('entity_type.manager')->getStorage('field_config')->load("media.image.$sourceField")->setTranslatable(FALSE)->save();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $storage->resetCache();
    [$shared, $asked] = $this->callWithSampling(['mid' => (int) $media->id(), 'langcode' => 'de', 'overwrite' => TRUE], 'x');
    $this->assertFalse($shared->result->structuredContent['success'] ?? TRUE, 'One alt text for every language was written as the German one: ' . json_encode($shared->result->structuredContent));
    $this->assertNull($asked);
    $this->container->get('entity_type.manager')->getStorage('field_config')->load("media.image.$sourceField")->setTranslatable(TRUE)->save();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $storage->resetCache();

    // A language the item is not in is refused, and nothing is asked.
    [$refused, $sampling] = $this->callWithSampling(['mid' => (int) $media->id(), 'langcode' => 'fr'], 'x');
    $this->assertFalse($refused->result->structuredContent['success'] ?? TRUE, json_encode($refused->result->structuredContent));
    $this->assertNull($sampling, 'The client was asked to describe an image for a language the item is not in.');
  }

  /**
   * The client's model describes the image; the text lands as alt.
   */
  public function testSamplingWritesAltText(): void {
    [$response, $sampling] = $this->callWithSampling(['mid' => (int) $this->media->id()], 'A tiny transparent pixel.');

    $this->assertNotNull($sampling, 'The tool asked the client to describe the image.');
    $this->assertTrue($response->result->structuredContent['success'], $response->result->structuredContent['message'] ?? '');
    $this->assertSame('A tiny transparent pixel.', $response->result->structuredContent['data']['alt']);

    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache([(int) $this->media->id()]);
    $reloaded = $storage->load((int) $this->media->id());
    $sourceField = $reloaded->getSource()->getConfiguration()['source_field'];
    $this->assertSame('A tiny transparent pixel.', $reloaded->get($sourceField)->alt);

    // The change is a revision of its own, by this user, as an edit on the
    // site's form is: what the item was before can be read and put back.
    $revisions = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition('mid', $this->media->id())->sort('vid')->execute();
    $this->assertCount(2, $revisions, 'The alt text was written into the revision that was there: the item has no history of it.');
    $before = $storage->loadRevision(array_key_first($revisions));
    $this->assertSame('', (string) $before->get($sourceField)->alt);
    $this->assertSame((int) $this->container->get('current_user')->id(), (int) $reloaded->getRevisionUserId());
    $this->assertStringContainsString('MCP Tools', (string) $reloaded->getRevisionLogMessage());
  }

  /**
   * Without the sampling capability the tool refuses with guidance.
   */
  public function testWithoutSamplingCapabilityRefuses(): void {
    $handler = $this->buildHandler();

    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnCallback(
      static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities' ? [] : $default,
    );
    $session->method('getId')->willReturn(Uuid::v4());

    $request = (new CallToolRequest('mcp_generate_alt_text', [
      'mid' => (int) $this->media->id(),
    ]))->withId(2);

    $fiber = new \Fiber(static fn() => $handler->handle($request, $session));
    $value = $fiber->start();
    while (!$fiber->isTerminated()) {
      $value = $fiber->resume();
    }
    $response = $fiber->getReturn();

    $this->assertFalse($response->result->structuredContent['success']);
    $this->assertStringContainsString('sampling', $response->result->structuredContent['message']);
  }

  /**
   * An image the user may not see is not sent to be described.
   *
   * Update access alone was asked: an unpublished image went to the
   * client's model for one who may edit media but not see that item
   * (audit of 1.0.0-beta43).
   */
  public function testAnImageTheUserMayNotSee(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $first = $storage->load($this->media->id());
    $sourceField = $first->getSource()->getConfiguration()['source_field'];
    $hidden = Media::create([
      'bundle' => 'image',
      'name' => 'Not yet public',
      'status' => 0,
      'uid' => 1,
      $sourceField => ['target_id' => $first->get($sourceField)->target_id, 'alt' => ''],
    ]);
    $hidden->save();
    $this->setUpCurrentUser([], ['mcp_tools use media', 'view media', 'update any media']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    [$response] = $this->callWithSampling(['mid' => (int) $hidden->id()], 'Described though not seen.');
    $answer = $response->result->structuredContent;
    $this->assertFalse($answer['success'] ?? TRUE, 'An image the user may not see was described: ' . json_encode($answer));
    $storage->resetCache();
    $this->assertSame('', (string) $storage->load($hidden->id())->get($sourceField)->alt);
  }

}
