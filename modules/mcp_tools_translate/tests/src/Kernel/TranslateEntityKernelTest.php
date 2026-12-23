<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\media\Entity\Media;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A term and a menu link get a language version.
 *
 * The translate tools knew nodes. A site in two languages has its terms and
 * its menu in two languages too, and no tool reached them (lead 2 of the
 * second look, 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class TranslateEntityKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use MediaTypeCreationTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'taxonomy', 'link', 'menu_link_content', 'language',
    'content_translation', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_translate',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Vocabulary::create(['vid' => 'plain', 'name' => 'Plain'])->save();
    $this->container->get('content_translation.manager')->setEnabled('taxonomy_term', 'tags', TRUE);
    $this->container->get('content_translation.manager')->setEnabled('menu_link_content', 'menu_link_content', TRUE);
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * A term is read, translated, and its translation updated.
   */
  public function testATermIsTranslated(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour', 'description' => ['value' => 'About colours.', 'format' => 'plain_text']]);
    $term->save();
    $tid = (int) $term->id();

    [$ok, $said, $data] = $this->call('mcp_translate_get_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid]);
    $this->assertTrue($ok, $said);
    $this->assertSame('Colour', $data['fields']['name']['source'] ?? NULL);
    $this->assertSame(['en'], $data['languages']);

    [$ok, $said, $data] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid, 'language' => 'fr', 'values' => ['name' => 'Couleur']]);
    $this->assertTrue($ok, $said);
    $this->assertTrue($data['created'] ?? NULL);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $this->assertSame('Couleur', $storage->load($tid)->getTranslation('fr')->getName());
    $this->assertSame('Colour', $storage->load($tid)->getName(), 'The source changed.');
    // What was not given starts as the source has it, as Drupal's own form.
    $this->assertSame('About colours.', $storage->load($tid)->getTranslation('fr')->getDescription());

    [$ok, $said, $data] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid, 'language' => 'fr', 'values' => ['description' => 'Sur les couleurs.']]);
    $this->assertTrue($ok, $said);
    $this->assertFalse($data['created'] ?? NULL);
    $storage->resetCache();
    $this->assertSame('Sur les couleurs.', $storage->load($tid)->getTranslation('fr')->getDescription());
    $this->assertSame('Couleur', $storage->load($tid)->getTranslation('fr')->getName(), 'An update of one field took the other.');

    [$ok, $said, $data] = $this->call('mcp_translate_get_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid, 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $this->assertSame('Couleur', $data['fields']['name']['translation'] ?? NULL);
  }

  /**
   * A menu link's title is translated.
   */
  public function testAMenuLinkIsTranslated(): void {
    $link = MenuLinkContent::create(['title' => 'About', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'main']);
    $link->save();
    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'menu_link_content', 'id' => (int) $link->id(), 'language' => 'fr', 'values' => ['title' => 'À propos']]);
    $this->assertTrue($ok, $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');
    $storage->resetCache();
    $this->assertSame('À propos', $storage->load($link->id())->getTranslation('fr')->getTitle());
    $this->assertSame('About', $storage->load($link->id())->getTitle());
  }

  /**
   * A media item and a content block are translated the same way.
   */
  public function testAMediaItemAndAContentBlock(): void {
    $this->enableModules(['file', 'image', 'media', 'block_content']);
    foreach (['file', 'media', 'block_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['media']);
    $this->createMediaType('file', ['id' => 'document', 'label' => 'Document']);
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $translation = $this->container->get('content_translation.manager');
    $translation->setEnabled('media', 'document', TRUE);
    $translation->setEnabled('block_content', 'basic', TRUE);
    $this->container->get('kernel')->rebuildContainer();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $media = Media::create(['bundle' => 'document', 'name' => 'Annual report']);
    $media->save();
    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'media', 'id' => (int) $media->id(), 'language' => 'fr', 'values' => ['name' => 'Rapport annuel']]);
    $this->assertTrue($ok, $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('media');
    $storage->resetCache();
    $this->assertSame('Rapport annuel', $storage->load($media->id())->getTranslation('fr')->getName());
    $this->assertSame('Annual report', $storage->load($media->id())->getName());

    $block = BlockContent::create(['type' => 'basic', 'info' => 'Opening hours']);
    $block->save();
    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'block_content', 'id' => (int) $block->id(), 'language' => 'fr', 'values' => ['info' => 'Heures d\'ouverture']]);
    $this->assertTrue($ok, $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('block_content');
    $storage->resetCache();
    $this->assertSame('Heures d\'ouverture', $storage->load($block->id())->getTranslation('fr')->label());
    $this->assertSame('Opening hours', $storage->load($block->id())->label());
  }

  /**
   * What cannot work is refused, with the way on, and nothing is saved.
   */
  public function testWhatCannotWorkIsRefused(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour']);
    $term->save();
    $plain = Term::create(['vid' => 'plain', 'name' => 'Plain']);
    $plain->save();
    $base = ['entity_type' => 'taxonomy_term', 'id' => (int) $term->id(), 'language' => 'fr'];

    [$ok, $said] = $this->call('mcp_translate_entity', ['values' => ['nope' => 'x']] + $base);
    $this->assertFalse($ok);
    $this->assertStringContainsString('name', $said, 'The fields that can be translated were not named.');

    [$ok, $said] = $this->call('mcp_translate_entity', ['language' => 'de', 'values' => ['name' => 'Farbe']] + $base);
    $this->assertFalse($ok, 'A language the site does not have was taken.');

    [$ok, $said] = $this->call('mcp_translate_entity', ['language' => 'en', 'values' => ['name' => 'Color']] + $base);
    $this->assertFalse($ok, 'The source language was "translated".');

    [$ok, $said] = $this->call('mcp_translate_entity', ['id' => (int) $plain->id(), 'values' => ['name' => 'Simple']] + $base);
    $this->assertFalse($ok, 'A vocabulary that is not enabled for translation was translated.');
    $this->assertStringContainsString('content-language', $said, 'It did not say where a person enables it.');

    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'node', 'id' => 1, 'language' => 'fr', 'values' => ['title' => 'x']]);
    $this->assertFalse($ok);
    $this->assertStringContainsString('mcp_translate_content', $said, 'A node was not pointed to its own tool.');

    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $this->assertFalse($storage->load($term->id())->hasTranslation('fr'), 'A refused call left a translation.');
  }

  /**
   * A field the user may not edit is not set through a translation.
   */
  public function testFieldAccessDecides(): void {
    $this->enableModules(['mcp_tools_translate_test']);
    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour', 'description' => ['value' => 'About colours.', 'format' => 'plain_text']]);
    $term->save();
    // The first user is uid 1; this one may edit and translate terms.
    $this->createUser();
    $this->setUpCurrentUser([], [
      'access content', 'edit terms in tags', 'translate tags taxonomy_term', 'create content translations',
      'update content translations', 'mcp_tools use translation',
    ]);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $call = ['entity_type' => 'taxonomy_term', 'id' => (int) $term->id(), 'language' => 'fr'];

    $this->container->get('state')->set('mcp_tools_translate_test.no_edit', 'description');
    [$ok, $said] = $this->call('mcp_translate_entity', $call + ['values' => ['name' => 'Couleur', 'description' => 'Sur les couleurs.']]);
    $this->assertFalse($ok, 'A field this user may not edit was set through a translation.');
    $this->assertStringContainsString('description', $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $this->assertFalse($storage->load($term->id())->hasTranslation('fr'), 'A refused call left a translation.');

    // The fields the user may edit are taken.
    [$ok, $said] = $this->call('mcp_translate_entity', $call + ['values' => ['name' => 'Couleur']]);
    $this->assertTrue($ok, $said);
  }

  /**
   * Under a workflow a new language version waits, and what is live stays.
   */
  public function testANewVersionOfModeratedContentWaits(): void {
    $this->enableModules(['workflows', 'content_moderation']);
    $this->installEntitySchema('content_moderation_state');
    $this->installConfig(['content_moderation']);
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'taxonomy_term', 'tags');
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour', 'moderation_state' => 'published']);
    $term->save();
    $tid = (int) $term->id();
    // The service was built before the workflow modules were there.
    $this->container->get('kernel')->rebuildContainer();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    [$ok, $said, $data] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid, 'language' => 'fr', 'values' => ['name' => 'Couleur']]);
    $this->assertTrue($ok, $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $this->assertFalse($storage->load($tid)->hasTranslation('fr'), 'The French version went live past the workflow: ' . $said);
    $this->assertStringContainsString('not live', $said, 'The answer does not say that it waits.');
    $waiting = $storage->loadRevision($storage->getLatestTranslationAffectedRevisionId($tid, 'fr'));
    $this->assertSame('Couleur', $waiting->getTranslation('fr')->getName());
    $this->assertSame('Colour', $storage->load($tid)->getName(), 'What is live changed.');

    // The read shows the version that waits, not nothing.
    [, , $data] = $this->call('mcp_translate_get_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid, 'language' => 'fr']);
    $this->assertSame('Couleur', $data['fields']['name']['translation'] ?? NULL);

    // An update goes to the version that waits, and makes no second one.
    [$ok, $said, $data] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => $tid, 'language' => 'fr', 'values' => ['name' => 'Couleurs']]);
    $this->assertTrue($ok, $said);
    $this->assertFalse($data['created'] ?? NULL, 'An update of a version that waits was taken for a new one.');
    $storage->resetCache();
    $this->assertFalse($storage->load($tid)->hasTranslation('fr'), 'The update of a draft went live: ' . $said);
    $this->assertSame('Couleurs', $storage->loadRevision($storage->getLatestTranslationAffectedRevisionId($tid, 'fr'))->getTranslation('fr')->getName());
  }

  /**
   * A translator who may not edit the term translates it, as on the site.
   *
   * Drupal's translation pages let a role with the translate permissions
   * translate what it may not edit. The tool also asked for edit rights.
   */
  public function testATranslatorWhoMayNotEditTranslates(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour']);
    $term->save();
    // The first user is uid 1; this one translates and does not edit.
    $this->createUser();
    $this->setUpCurrentUser([], [
      'access content', 'translate tags taxonomy_term', 'create content translations', 'update content translations',
      'mcp_tools use translation',
    ]);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->assertFalse($term->access('update'), 'The test user may edit the term after all.');
    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => (int) $term->id(), 'language' => 'fr', 'values' => ['name' => 'Couleur']]);
    $this->assertTrue($ok, 'A translator was refused what Drupal lets them do: ' . $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $this->assertSame('Couleur', $storage->load($term->id())->getTranslation('fr')->getName());
    $this->assertSame('Colour', $storage->load($term->id())->getName(), 'The translator changed the source.');
  }

  /**
   * A translator who may not see a term does not translate it.
   *
   * Drupal's page to add a translation asks for the right to see the item.
   * The tool did not: a translator made a published French copy of an
   * unpublished term, which anyone could then read (focused review,
   * 2026-11-28). Reading it for translation asks the same.
   */
  public function testATranslatorWhoMayNotSeeTheTermDoesNotTranslateIt(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Project Falcon', 'status' => 0]);
    $term->save();
    // The first user is uid 1; this one translates and may not see it.
    $this->createUser();
    $this->setUpCurrentUser([], [
      'access content', 'translate tags taxonomy_term', 'create content translations', 'mcp_tools use translation',
    ]);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->assertFalse($term->access('view'), 'The test user may see the term after all.');
    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => (int) $term->id(), 'language' => 'fr', 'values' => ['status' => TRUE]]);
    $this->assertFalse($ok, 'A translator made a translation of a term they may not see: ' . $said);
    $this->assertStringNotContainsString('Project Falcon', $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('taxonomy_term');
    $storage->resetCache();
    $this->assertFalse($storage->load($term->id())->hasTranslation('fr'));
    [$ok, $said] = $this->call('mcp_translate_get_entity', ['entity_type' => 'taxonomy_term', 'id' => (int) $term->id()]);
    $this->assertFalse($ok);
    $this->assertStringNotContainsString('Project Falcon', $said);
  }

  /**
   * Drupal's translation permissions decide, by the rule content has.
   *
   * One rule for nodes and the rest (cloud review, 2026-11-28: it had been
   * copied, and only the copy for nodes wrote the refusal to the log).
   */
  public function testTranslationAccessDecides(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Colour']);
    $term->save();
    // The first user is uid 1; this one may edit terms and not translate.
    $this->createUser();
    $this->setUpCurrentUser([], ['access content', 'edit terms in tags']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    [$ok, $said] = $this->call('mcp_translate_entity', ['entity_type' => 'taxonomy_term', 'id' => (int) $term->id(), 'language' => 'fr', 'values' => ['name' => 'Couleur']]);
    $this->assertFalse($ok, 'A user without a translate permission translated: ' . $said);
    $this->assertStringContainsString("'translate tags taxonomy_term'", $said, 'The permission that is missing was not named.');
    $logged = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['variables'])
      ->condition('type', 'mcp_tools')
      ->execute()
      ->fetchCol();
    $this->assertNotEmpty(array_filter($logged, fn($v) => str_contains((string) $v, 'translate_access_denied') && str_contains((string) $v, 'taxonomy_term')), 'The refusal is not in the log.');
  }

  /**
   * An unpublished translation of a published term is not shown.
   *
   * View access was asked of the source language: the French name of a
   * term whose French version is not published was shown to anyone who
   * may see the English one (audit of 1.0.0-beta43).
   */
  public function testAnUnpublishedTranslationIsNotShown(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Opening hours', 'status' => 1]);
    $term->save();
    $term->addTranslation('fr', ['name' => 'Fermeture secrète', 'status' => 0])->save();
    $this->setUpCurrentUser([], ['access content', 'mcp_tools use translation']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_translate.entity_translation');
    $read = $service->getTranslatable('taxonomy_term', (int) $term->id(), 'fr');
    $this->assertStringNotContainsString('secrète', json_encode($read, JSON_UNESCAPED_UNICODE), 'An unpublished translation was shown: ' . json_encode($read, JSON_UNESCAPED_UNICODE));
    $this->assertSame('ACCESS_DENIED', $read['code'] ?? NULL, json_encode($read));
    $this->assertTrue($service->getTranslatable('taxonomy_term', (int) $term->id())['success']);
  }

  /**
   * A term is shown as the user may see it, in the language it is shown.
   *
   * The status condition matched a published French row and the
   * unpublished English name went out (review of the audit fixes).
   */
  public function testATermIsListedAsItIsSeen(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Secret name', 'status' => 0, 'langcode' => 'en']);
    $term->save();
    $term->addTranslation('fr', ['name' => 'Nom public', 'status' => 1])->save();
    $this->setUpCurrentUser([], ['access content']);
    $taxonomy = $this->container->get('mcp_tools.taxonomy');
    $this->assertStringNotContainsString('Secret name', json_encode($taxonomy->getTerms('tags')), 'An unpublished term went out by its translation.');
    $this->assertStringNotContainsString('Secret name', json_encode($taxonomy->searchTerms('name')));
    $this->setUpCurrentUser([], []);
    $this->assertSame([], array_filter(array_column($taxonomy->getVocabularies()['vocabularies'], 'term_count')), 'A user who may see no content was given term counts.');
  }

}
