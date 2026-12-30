<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\file\Entity\File;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the audit before 1.0.0 found (2026-12-29), tried for real.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class IdentityAndHiddenFieldsKernelTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use RunsToolsTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'image', 'media', 'node', 'language', 'content_translation',
    'serialization', 'jsonapi', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_batch',
    'mcp_tools_jsonapi', 'mcp_tools_media', 'mcp_tools_translate', 'mcp_tools_analysis', 'mcp_tools_undo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'file', 'media', 'node', 'mcp_tool_call'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'file', 'image', 'media', 'node', 'language', 'mcp_tools', 'mcp_tools_jsonapi']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    foreach (['article', 'secret'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    // User 1 owns what the caller may not touch.
    $this->createUser([], 'owner');
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.entity_access', TRUE)
      ->save();
    $this->setUpCurrentUser([], [
      'access content', 'view own unpublished content', 'create article content', 'edit own article content', 'translate article node',
      'create content translations', 'update content translations', 'mcp_tools use content', 'mcp_tools use batch',
      'mcp_tools use jsonapi', 'mcp_tools use media', 'mcp_tools use translation', 'mcp_tools use analysis',
      'view media', 'create media',
    ]);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * A node of the caller, and one of user 1 the caller may not edit.
   *
   * @return \Drupal\node\Entity\Node[]
   *   Mine, theirs.
   */
  private function twoNodes(): array {
    $mine = Node::create(['type' => 'article', 'title' => 'Mine', 'uid' => $this->container->get('current_user')->id(), 'status' => 1]);
    $mine->save();
    $theirs = Node::create(['type' => 'secret', 'title' => 'Theirs', 'uid' => 1, 'status' => 0]);
    $theirs->save();
    return [$mine, $theirs];
  }

  /**
   * The title and type a node has in the database now.
   */
  private function now(Node $node): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $fresh = $storage->load($node->id());
    return $fresh === NULL ? 'gone' : $fresh->getTitle() . '/' . $fresh->bundle();
  }

  /**
   * Another node's id among the fields does not write over that node.
   */
  public function testAnIdAmongTheFieldsIsRefused(): void {
    [$mine, $theirs] = $this->twoNodes();
    $this->config('mcp_tools_jsonapi.settings')->set('allow_write_operations', TRUE)->save();
    $result = $this->container->get('mcp_tools_content.content')->updateContent((int) $mine->id(), ['nid' => (int) $theirs->id()]);
    $this->assertSame('Theirs/secret', $this->now($theirs), json_encode($result));
    $this->assertFalse($result['success']);
  }

  /**
   * The same through the batch and the JSON:API update.
   */
  public function testAnIdAmongTheFieldsIsRefusedElsewhere(): void {
    [$mine, $theirs] = $this->twoNodes();
    $this->config('mcp_tools_jsonapi.settings')->set('allow_write_operations', TRUE)->save();
    $batch = $this->container->get('mcp_tools_batch.batch')->updateMultipleContent([['id' => (int) $mine->id(), 'fields' => ['nid' => (int) $theirs->id()]]]);
    $this->assertSame('Theirs/secret', $this->now($theirs), 'batch: ' . json_encode($batch));
    $json = $this->container->get('mcp_tools_jsonapi.service')->updateEntity('node', $mine->uuid(), ['nid' => (int) $theirs->id()]);
    $this->assertSame('Theirs/secret', $this->now($theirs), 'jsonapi: ' . json_encode($json));
  }

  /**
   * The type is asked for, not slipped in as a field.
   */
  public function testATypeAmongTheFieldsIsRefused(): void {
    $service = $this->container->get('mcp_tools_content.content');
    $result = $service->createContent('article', 'Slipped', ['type' => 'secret']);
    $count = $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'secret')->count()->execute();
    $this->assertSame(0, (int) $count, json_encode($result));
    [$mine] = $this->twoNodes();
    $service->updateContent((int) $mine->id(), ['type' => 'secret']);
    $this->assertSame('Mine/article', $this->now($mine));
  }

  /**
   * A new translation sets no owner and no status the user may not set.
   */
  public function testANewTranslationAsksFieldAccess(): void {
    [$mine] = $this->twoNodes();
    $mine->setUnpublished()->save();
    $result = $this->container->get('mcp_tools_translate.translation')->translateContent((int) $mine->id(), 'fr', [
      'title' => 'Le mien', 'status' => 1, 'uid' => 1, 'promote' => 1,
    ]);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $node = $storage->load($mine->id());
    if ($node->hasTranslation('fr')) {
      $fr = $node->getTranslation('fr');
      $this->assertFalse($fr->isPublished(), 'published: ' . json_encode($result));
      $this->assertNotSame(1, (int) $fr->getOwnerId());
    }
    $this->assertFalse($result['success'], json_encode($result));
  }

  /**
   * A private file of someone else is not put in a media item all may see.
   */
  public function testAPrivateFileOfAnotherIsNotAttached(): void {
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private', 0775, TRUE);
    $this->container->get('kernel')->rebuildContainer();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->createMediaType('file', ['id' => 'document']);
    file_put_contents('private://salaries.txt', 'secret');
    $file = File::create(['uri' => 'private://salaries.txt', 'uid' => 1, 'status' => 1]);
    $file->save();
    $this->assertFalse($file->access('download'), 'The caller could read it already: the test shows nothing.');
    // Through the tool: SaveGuard looks at the saves of a tool call.
    $result = $this->runTool('mcp_create_media', ['bundle' => 'document', 'name' => 'x', 'source_field_value' => (string) $file->id()])->getResult();
    $this->assertCount(0, Media::loadMultiple(), (string) $result->getMessage());
    $this->assertFalse($result->isSuccess());
    $this->assertStringContainsString('may not use file', (string) $result->getMessage());

    // One the caller may read is attached as before.
    file_put_contents('public://open.txt', 'open');
    $open = File::create(['uri' => 'public://open.txt', 'uid' => 1, 'status' => 1]);
    $open->save();
    $result = $this->runTool('mcp_create_media', ['bundle' => 'document', 'name' => 'y', 'source_field_value' => (string) $open->id()])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
  }

  /**
   * The SEO and accessibility checks tell nothing of content not to be seen.
   */
  public function testTheAnalyzersAskViewAccess(): void {
    [, $theirs] = $this->twoNodes();
    foreach (['analyzeSeo', 'checkAccessibility'] as $method) {
      $result = $this->container->get('mcp_tools_analysis.analysis')->$method('node', (int) $theirs->id());
      $this->assertStringNotContainsString('Theirs', json_encode($result), $method);
      $this->assertFalse($result['success'], $method);
    }
  }

  /**
   * Undo's records are not read through the JSON:API tools.
   */
  public function testUndoRecordsAreInternal(): void {
    $this->assertTrue($this->container->get('entity_type.manager')->getDefinition('mcp_tool_call')->isInternal());
    $this->setUpCurrentUser([], ['mcp_tools use jsonapi', 'view mcp tool calls', 'undo mcp tool calls']);
    $result = $this->container->get('mcp_tools_jsonapi.service')->listEntities('mcp_tool_call');
    $this->assertFalse($result['success'], json_encode($result));
  }

  /**
   * A private file in one language stays, and comes in by none.
   */
  public function testAPrivateFileInAnotherLanguage(): void {
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private', 0775, TRUE);
    $this->container->get('kernel')->rebuildContainer();
    FieldStorageConfig::create(['field_name' => 'field_doc', 'entity_type' => 'node', 'type' => 'file'])->save();
    FieldConfig::create(['field_name' => 'field_doc', 'entity_type' => 'node', 'bundle' => 'article', 'translatable' => TRUE])->save();
    file_put_contents('private://salaries.txt', 'secret');
    $file = File::create(['uri' => 'private://salaries.txt', 'uid' => 1, 'status' => 1]);
    $file->save();
    $this->assertFalse($file->access('download'));
    $save = function (Node $node): ?string {
      $context = $this->container->get('mcp_tools.tool_call_context');
      $context->enter();
      try {
        $node->save();
        return NULL;
      }
      catch (EntityStorageException $e) {
        return $e->getMessage();
      }
      finally {
        $context->leave();
      }
    };

    // Added in French, saved through the page in English.
    [$mine] = $this->twoNodes();
    $mine->addTranslation('fr', ['title' => 'Le mien', 'field_doc' => ['target_id' => $file->id()]]);
    $this->assertStringContainsString('may not use file', (string) $save($mine), 'A private file came in with a translation.');

    // There already, put there by one who may: the rest can be edited.
    $theirs = Node::create(['type' => 'article', 'title' => 'With a file', 'uid' => 1, 'status' => 1]);
    $theirs->addTranslation('fr', ['title' => 'Avec un fichier', 'field_doc' => ['target_id' => $file->id()]]);
    $theirs->save();
    $theirs = Node::load($theirs->id());
    $theirs->getTranslation('fr')->setTitle('Nouveau titre');
    $this->assertNull($save($theirs->getTranslation('fr')));
  }

}
