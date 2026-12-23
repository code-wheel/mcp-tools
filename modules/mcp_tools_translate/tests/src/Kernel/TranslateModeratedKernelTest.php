<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A new translation of moderated content waits as a draft.
 *
 * It was made in the state of its source: with the source published, the
 * translation went live at once, past the review the workflow is for
 * (seen on 2026-11-21, said in the notes and not changed until now).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class TranslateModeratedKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'workflows', 'content_moderation', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_translate', 'mcp_tools_moderation',
  ];

  /**
   * The text to translate is what is live, and a waiting draft is named.
   *
   * With a draft of the source waiting, a translator's read gave the live
   * text and no word of the draft: the translation was of text about to be
   * replaced.
   */
  public function testAWaitingSourceDraftIsNamed(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_translate.translation');

    $node = Node::create(['type' => 'article', 'title' => 'Hours', 'moderation_state' => 'published']);
    $node->save();
    $plain = $service->getTranslatableContent((int) $node->id());
    $this->assertTrue($plain['success'], json_encode($plain));
    $this->assertArrayNotHasKey('source_draft', $plain['data'], 'A draft was named where none waits.');

    $node->setTitle('Hours, new');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();
    $read = $service->getTranslatableContent((int) $node->id());
    $this->assertTrue($read['success'], json_encode($read));
    $this->assertSame('Hours', $read['data']['title'], 'The text to translate is not what is live.');
    $this->assertSame('Hours, new', $read['data']['source_draft']['title'] ?? NULL, 'The draft that waits was not named.');
    $this->assertStringContainsString('draft', (string) ($read['data']['message'] ?? ''));
  }

  /**
   * The French translation of published content is not live until it is.
   */
  public function testTheTranslationWaits(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $node = Node::create(['type' => 'article', 'title' => 'Hours', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();

    $result = $this->container->get('mcp_tools_translate.translation')->translateContent($nid, 'fr', ['title' => 'Heures']);
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertStringContainsString('mcp_moderation_set_state', (string) ($result['data']['message'] ?? ''));

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertFalse($storage->load($nid)->hasTranslation('fr'), 'The translation went live past the workflow.');
    $latest = $storage->loadRevision($storage->getLatestRevisionId($nid));
    $this->assertTrue($latest->hasTranslation('fr'));
    $this->assertSame('draft', $latest->getTranslation('fr')->get('moderation_state')->value);

    // The way on the answer names reaches the translation: language.
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_moderation_set_state');
    foreach (['entity_type' => 'node', 'entity_id' => $nid, 'state' => 'published', 'language' => 'fr'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertTrue($tool->getResult()->isSuccess(), (string) $tool->getResult()->getMessage());
    $storage->resetCache();
    $live = $storage->load($nid);
    $this->assertTrue($live->hasTranslation('fr'), 'The French version was not published.');
    $this->assertSame('Heures', $live->getTranslation('fr')->getTitle());
    $this->assertSame('Hours', $live->getTitle(), 'The source changed too.');
  }

  /**
   * A new translation made while a draft of the source waits keeps it.
   *
   * The new translation starts from what is live, so its revision is newer
   * than the source's draft. After the translation is published the draft
   * is older than what is live, and still waits: Drupal asks whether the
   * newest revision of a language was ever live, not whether it is newer
   * (a guard, written 2026-11-28, with the English draft published last).
   */
  public function testASourceDraftOutlivesANewTranslation(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $node = Node::create(['type' => 'article', 'title' => 'Hours', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $node->setTitle('Hours, new');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();

    $result = $this->container->get('mcp_tools_translate.translation')->translateContent($nid, 'fr', ['title' => 'Heures']);
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $published = $this->container->get('mcp_tools_moderation.moderation')->setModerationState('node', $nid, 'published', '', 'fr');
    $this->assertTrue($published['success'] ?? FALSE, json_encode($published));

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $live = $storage->load($nid);
    $this->assertSame('Heures', $live->getTranslation('fr')->getTitle(), 'The French version was not published.');
    $this->assertSame('Hours', $live->getTitle(), 'The English draft went live with the French version.');
    $english = $storage->loadRevision($storage->getLatestTranslationAffectedRevisionId($nid, 'en'))->getTranslation('en');
    $this->assertSame('Hours, new', $english->getTitle(), 'The English draft was lost.');
    $this->assertSame('draft', $english->get('moderation_state')->value);
    $this->assertTrue($this->container->get('content_moderation.moderation_information')->hasPendingRevision($live), 'Drupal no longer sees the English draft as waiting.');

    // The English draft is published in its turn: French stays.
    $published = $this->container->get('mcp_tools_moderation.moderation')->setModerationState('node', $nid, 'published', '', 'en');
    $this->assertTrue($published['success'] ?? FALSE, json_encode($published));
    $storage->resetCache();
    $live = $storage->load($nid);
    $this->assertSame('Hours, new', $live->getTitle(), 'The English draft did not go live.');
    $this->assertSame('Heures', $live->getTranslation('fr')->getTitle(), 'Publishing English took the French version back.');
  }

}
