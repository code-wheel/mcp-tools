<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * Each language's waiting draft is its own, as Drupal keeps them.
 *
 * A model asked to edit a waiting draft gave language "en" with the edit
 * (framework run of 2026-11-24): the update with a language loaded what
 * is live, so the live summary changed and the draft was buried under a
 * newer revision. The tools took the newest revision of all languages,
 * which may hold another language's draft. Drupal takes the newest
 * revision of the one language and makes the new revision with
 * createRevision(), so a draft neither leaks nor is lost.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class TranslationDraftsKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'workflows', 'content_moderation', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content',
    'mcp_tools_translate', 'mcp_tools_moderation',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'report', 'name' => 'Report'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'report', TRUE);
    FieldStorageConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'bundle' => 'report', 'translatable' => TRUE])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'report');
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function call(string $id, array $input): array {
    $tool = $this->runTool($id, $input);
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * A published report, in English and French if asked.
   */
  private function published(bool $french): int {
    $node = Node::create(['type' => 'report', 'title' => 'Winter plan', 'field_summary' => 'Costs are not known yet.', 'moderation_state' => 'published']);
    $node->save();
    if ($french) {
      $node->addTranslation('fr', ['title' => 'Plan d\'hiver', 'field_summary' => 'Coûts inconnus.', 'moderation_state' => 'published'])->save();
    }
    return (int) $node->id();
  }

  /**
   * A draft of one language that waits, made as Drupal's own form does.
   */
  private function draft(int $nid, string $langcode, string $title): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $active = $storage->loadRevision($storage->getLatestTranslationAffectedRevisionId($nid, $langcode))->getTranslation($langcode);
    $draft = $storage->createRevision($active, FALSE);
    $draft->setTitle($title);
    $draft->set('moderation_state', 'draft');
    $draft->save();
  }

  /**
   * The newest revision of one language, and what is live in it.
   *
   * @return array{0: \Drupal\node\NodeInterface, 1: \Drupal\node\NodeInterface}
   *   The newest version of the language, and the live one.
   */
  private function versions(int $nid, string $langcode): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $newest = $storage->loadRevision($storage->getLatestTranslationAffectedRevisionId($nid, $langcode))->getTranslation($langcode);
    $live = $storage->load($nid);
    $this->assertInstanceOf(NodeInterface::class, $live);
    return [$newest, $live->hasTranslation($langcode) ? $live->getTranslation($langcode) : $live];
  }

  /**
   * The edit of the run: a language given, the draft of that language.
   */
  public function testAnEditInItsOwnLanguageGoesToTheDraft(): void {
    $nid = $this->published(FALSE);
    $this->draft($nid, 'en', 'Winter plan, second version');

    [$ok, $said] = $this->call('mcp_update_content', ['nid' => $nid, 'language' => 'en', 'updates' => ['field_summary' => 'Costs are checked.']]);
    $this->assertTrue($ok, $said);
    [$newest, $live] = $this->versions($nid, 'en');
    $this->assertSame('Costs are not known yet.', $live->get('field_summary')->value, 'What visitors see changed.');
    $this->assertSame('Winter plan', $live->getTitle());
    $this->assertSame('Winter plan, second version', $newest->getTitle(), 'The draft was buried.');
    $this->assertSame('Costs are checked.', $newest->get('field_summary')->value);
    $this->assertSame('draft', $newest->get('moderation_state')->value);
  }

  /**
   * The same edit without a language, on a type that can be translated.
   *
   * Most content of a site with more languages has only its own.
   */
  public function testAPlainEditGoesToTheDraft(): void {
    $nid = $this->published(FALSE);
    $this->draft($nid, 'en', 'Winter plan, second version');

    [$ok, $said] = $this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['field_summary' => 'Costs are checked.']]);
    $this->assertTrue($ok, $said);
    [$newest, $live] = $this->versions($nid, 'en');
    $this->assertSame('Costs are not known yet.', $live->get('field_summary')->value, 'What visitors see changed.');
    $this->assertSame('Winter plan, second version', $newest->getTitle());
    $this->assertSame('Costs are checked.', $newest->get('field_summary')->value);
    $this->assertSame('draft', $newest->get('moderation_state')->value);
  }

  /**
   * An edit of French leaves the English draft waiting, and English edits
   * still go to it.
   */
  public function testAnotherLanguagesDraftStaysWaiting(): void {
    $nid = $this->published(TRUE);
    $this->draft($nid, 'en', 'Winter plan, second version');

    [$ok, $said] = $this->call('mcp_update_content', ['nid' => $nid, 'language' => 'fr', 'updates' => ['field_summary' => 'Coûts vérifiés.']]);
    $this->assertTrue($ok, $said);
    [, $liveFrench] = $this->versions($nid, 'fr');
    $this->assertSame('Coûts vérifiés.', $liveFrench->get('field_summary')->value);
    [$english, $liveEnglish] = $this->versions($nid, 'en');
    $this->assertSame('Winter plan', $liveEnglish->getTitle(), 'The English draft went live with the French edit.');
    $this->assertSame('Winter plan, second version', $english->getTitle(), 'The English draft was lost.');

    [$ok, $said] = $this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['field_summary' => 'Costs are checked.']]);
    $this->assertTrue($ok, $said);
    [$english, $liveEnglish] = $this->versions($nid, 'en');
    $this->assertSame('Costs are not known yet.', $liveEnglish->get('field_summary')->value, 'The English edit went live.');
    $this->assertSame('Winter plan, second version', $english->getTitle(), 'The English edit was made on what is live, not on the draft.');
    $this->assertSame('Costs are checked.', $english->get('field_summary')->value);
    $this->assertSame('Coûts vérifiés.', $this->versions($nid, 'fr')[1]->get('field_summary')->value, 'The French edit was undone.');
  }

  /**
   * Publishing the French draft publishes it, not the English one.
   */
  public function testPublishingOneLanguageLeavesTheOther(): void {
    $nid = $this->published(TRUE);
    $this->draft($nid, 'fr', 'Plan d\'hiver, deuxième version');
    $this->draft($nid, 'en', 'Winter plan, second version');

    [$ok, $said] = $this->call('mcp_moderation_set_state', ['entity_type' => 'node', 'entity_id' => $nid, 'state' => 'published', 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    [, $liveFrench] = $this->versions($nid, 'fr');
    $this->assertSame('Plan d\'hiver, deuxième version', $liveFrench->getTitle(), 'The French draft was not published: ' . $said);
    [$english, $liveEnglish] = $this->versions($nid, 'en');
    $this->assertSame('Winter plan', $liveEnglish->getTitle(), 'The English draft went live with the French one.');
    $this->assertSame('Winter plan, second version', $english->getTitle());
    $this->assertSame('draft', $english->get('moderation_state')->value);
  }

  /**
   * A translation that waits as a draft is not made a second time.
   *
   * Only what is live was looked at: the second one was saved on top and
   * the text of the first was lost to view (audit before 1.0.0).
   */
  public function testAWaitingTranslationIsNotBuriedByAnother(): void {
    $nid = $this->published(FALSE);
    [$ok, $said] = $this->call('mcp_translate_content', ['nid' => $nid, 'language' => 'fr', 'translations' => ['title' => 'Le premier', 'field_summary' => 'Coûts.']]);
    $this->assertTrue($ok, $said);
    [$ok, $said] = $this->call('mcp_translate_content', ['nid' => $nid, 'language' => 'fr', 'translations' => ['title' => 'Le second', 'field_summary' => 'Coûts.']]);
    $this->assertSame('Le premier', $this->versions($nid, 'fr')[0]->getTitle(), $said);
    $this->assertFalse($ok, $said);
    $this->assertStringContainsString('mcp_update_content', $said);
    [$ok, $said] = $this->call('mcp_update_content', ['nid' => $nid, 'language' => 'fr', 'updates' => ['title' => 'Corrigé']]);
    $this->assertTrue($ok, $said);
    $this->assertSame('Corrigé', $this->versions($nid, 'fr')[0]->getTitle());
  }

}
