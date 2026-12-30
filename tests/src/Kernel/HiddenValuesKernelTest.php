<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Form\SettingsForm;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What a user may not see on the site is not told by a tool either.
 *
 * The second set of the audit before 1.0.0 (2026-12-29): the entity's
 * access was asked, and not its fields', a term's or a link's.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class HiddenValuesKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'link', 'file', 'image', 'node', 'language', 'content_translation',
    'taxonomy', 'views', 'views_ui', 'menu_link_content', 'serialization', 'jsonapi', 'dblog', 'update', 'tool', 'field_lock_test',
    'mcp_tools', 'mcp_tools_content', 'mcp_tools_jsonapi', 'mcp_tools_translate', 'mcp_tools_structure', 'mcp_tools_views',
    'mcp_tools_menus', 'mcp_tools_undo', 'mcp_tools_analysis',
  ];

  /**
   * What the caller of most tests may do.
   */
  private const CALLER = [
    'access content', 'create article content', 'edit own article content', 'translate article node',
    'create content translations', 'update content translations', 'mcp_tools use content', 'mcp_tools use jsonapi',
    'mcp_tools use translation', 'mcp_tools use structure', 'mcp_tools use undo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'file', 'node', 'taxonomy_term', 'menu_link_content', 'mcp_tool_call'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools', 'mcp_tools_jsonapi', 'mcp_tools_undo']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_notes', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_notes', 'entity_type' => 'node', 'bundle' => 'article', 'translatable' => TRUE])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->createUser([], 'owner');
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.entity_access', TRUE)
      ->save();
    $this->config('mcp_tools_jsonapi.settings')->set('allow_write_operations', TRUE)->save();
    $this->act(self::CALLER);
  }

  /**
   * Makes the current user one with these permissions.
   */
  private function act(array $permissions): void {
    $this->setUpCurrentUser([], $permissions);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * A published article of the caller, with a note nobody may view.
   */
  private function article(): Node {
    $node = Node::create([
      'type' => 'article',
      'title' => 'Open title',
      'uid' => $this->container->get('current_user')->id(),
      'status' => 1,
      'field_notes' => 'salary 90000',
    ]);
    $node->save();
    $this->container->get('state')->set('field_lock_test.hidden', ['field_notes']);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    return $node;
  }

  /**
   * The note can be seen again: the same calls must show it then.
   */
  private function showTheNote(): void {
    $this->container->get('state')->set('field_lock_test.hidden', []);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
  }

  /**
   * The node resource leaves out a field the user may not view.
   */
  public function testTheNodeResourceAsksFieldAccess(): void {
    $nid = (string) $this->article()->id();
    $provider = $this->container->get('mcp_tools.resource_provider.core');
    $this->assertStringNotContainsString('salary', json_encode($provider->readNode($nid)));
    $this->showTheNote();
    $this->assertStringContainsString('salary', json_encode($provider->readNode($nid)));
  }

  /**
   * A text edit does not answer whether a hidden field holds a text.
   */
  public function testATextEditTellsNothingOfAHiddenField(): void {
    $nid = (int) $this->article()->id();
    $service = $this->container->get('mcp_tools_content.content');
    $there = $service->editText($nid, 'field_notes', ['find' => 'a', 'replace_with' => 'a']);
    $notThere = $service->editText($nid, 'field_notes', ['find' => 'zzz', 'replace_with' => 'zzz']);
    $this->assertSame($notThere['error'] ?? 'saved', $there['error'] ?? 'saved');
    $this->assertSame('ACCESS_DENIED', $there['code'] ?? NULL, json_encode($there));
    $this->showTheNote();
    $this->assertTrue($service->editText($nid, 'field_notes', ['find' => '90000', 'replace_with' => '1'])['success']);
  }

  /**
   * The analyzers read no field the user may not view.
   */
  public function testTheAnalyzersLeaveOutAHiddenField(): void {
    FieldStorageConfig::create(['field_name' => 'field_memo', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'field_memo', 'entity_type' => 'node', 'bundle' => 'article'])->save();
    $memo = '<h2>Merger</h2><h4>Merger price</h4><p><a href="/merger-plan"></a></p>';
    foreach (['One', 'Two'] as $title) {
      $node = Node::create(['type' => 'article', 'title' => $title, 'status' => 1, 'field_memo' => ['value' => $memo, 'format' => 'plain_text']]);
      $node->save();
    }
    $analysis = $this->container->get('mcp_tools_analysis.analysis');
    $told = fn(): string => json_encode([
      $analysis->checkAccessibility('node', (int) $node->id()),
      $analysis->analyzeSeo('node', (int) $node->id())['data']['issues'] ?? [],
      $this->container->get('mcp_tools_analysis.link_analyzer')->findBrokenLinks(10, 'https://site.invalid'),
      $this->container->get('mcp_tools_analysis.duplicate_detector')->findDuplicateContent('article', 'field_memo')['data']['duplicate_count'],
    ]);
    $shown = $told();
    $this->assertStringContainsString('Merger price', $shown);
    $this->assertStringContainsString('merger-plan', $shown);
    $this->assertStringEndsWith(',1]', $shown);
    $this->container->get('state')->set('field_lock_test.hidden', ['field_memo']);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $hidden = $told();
    $this->assertStringNotContainsStringIgnoringCase('merger', $hidden);
    $this->assertStringEndsWith(',0]', $hidden);
  }

  /**
   * The text to translate leaves a hidden field out, and so does the check.
   */
  public function testTheTextToTranslateLeavesOutAHiddenField(): void {
    $nid = (int) $this->article()->id();
    $service = $this->container->get('mcp_tools_translate.translation');
    $this->assertStringNotContainsString('salary', json_encode($service->getTranslatableContent($nid)));
    // Not asked for either, and kept as the source has it, as Drupal's own
    // form keeps a field it does not show.
    $result = $service->translateContent($nid, 'fr', ['title' => 'Titre']);
    $this->assertTrue($result['success'], json_encode($result));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('salary 90000', Node::load($nid)->getTranslation('fr')->get('field_notes')->value);
    $this->showTheNote();
    $this->assertStringContainsString('salary', json_encode($service->getTranslatableContent($nid)));
  }

  /**
   * A list is not filtered by a field the user may not view.
   */
  public function testAListIsNotFilteredByAHiddenField(): void {
    $this->article();
    $service = $this->container->get('mcp_tools_jsonapi.service');
    $result = $service->listEntities('node', 'article', ['field_notes' => 'salary 90000']);
    $this->assertFalse($result['success'], json_encode($result));
    $this->assertStringContainsString('field_notes', $result['error']);
    $this->assertFalse($service->listEntities('node', NULL, ['field_notes' => 'salary 90000'])['success'], 'Without a bundle.');
    $this->assertSame(1, $service->listEntities('node', 'article', ['title' => 'Open title', 'status' => 1])['data']['total']);
    $this->showTheNote();
    $this->assertSame(1, $service->listEntities('node', 'article', ['field_notes' => 'salary 90000'])['data']['total']);
  }

  /**
   * Configuration is not content: the JSON:API tools leave it alone.
   */
  public function testTheJsonApiToolsLeaveConfigurationAlone(): void {
    $this->act(['administer content types', 'administer nodes', 'bypass node access', 'mcp_tools use jsonapi']);
    $type = NodeType::create(['type' => 'spare', 'name' => 'Spare']);
    $type->save();
    $service = $this->container->get('mcp_tools_jsonapi.service');
    $result = $service->deleteEntity('node_type', $type->uuid());
    $this->assertNotNull(NodeType::load('spare'), json_encode($result));
    $this->assertFalse($result['success']);
    $this->assertFalse($service->getEntity('node_type', $type->uuid())['success']);
    $offered = array_column($service->discoverTypes()['data']['types'], 'entity_type');
    $this->assertContains('node', $offered);
    $this->assertNotContains('node_type', $offered);
  }

  /**
   * A vocabulary's terms are the ones the user may see.
   */
  public function testAVocabularyLeavesOutUnpublishedTerms(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Term::create(['vid' => 'tags', 'name' => 'Open term', 'status' => 1])->save();
    Term::create(['vid' => 'tags', 'name' => 'Merger plan', 'status' => 0])->save();
    $service = $this->container->get('mcp_tools_structure.taxonomy');
    $result = $service->getVocabulary('tags');
    $this->assertStringNotContainsString('Merger', json_encode($result));
    $this->assertSame(['Open term'], array_column($result['data']['terms'], 'name'));
    $this->assertSame(1, $result['data']['total_terms']);
    $this->act(['access content', 'administer taxonomy', 'mcp_tools use structure']);
    $this->assertSame(2, $service->getVocabulary('tags')['data']['total_terms']);
  }

  /**
   * A new view of terms lists the published ones, as of other content.
   */
  public function testANewViewOfTermsListsPublishedOnes(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Term::create(['vid' => 'tags', 'name' => 'Open term', 'status' => 1])->save();
    Term::create(['vid' => 'tags', 'name' => 'Merger plan', 'status' => 0])->save();
    $this->act(['administer views', 'access content', 'mcp_tools use views']);
    $result = $this->container->get('mcp_tools_views.views')->createView('terms', 'Terms', 'taxonomy_term', ['page_path' => 'terms']);
    $this->assertTrue($result['success'], json_encode($result));
    $this->act(['access content']);
    $view = Views::getView('terms');
    $view->execute();
    $this->assertSame(['Open term'], array_map(static fn($row) => $row->_entity->label(), $view->result));
  }

  /**
   * A menu link is not put under one of its own children.
   */
  public function testAMenuLinkIsNotPutUnderItsOwnChild(): void {
    $this->container->get('entity_type.manager')->getStorage('menu')->create(['id' => 'nav', 'label' => 'Nav'])->save();
    $this->act(['administer menu', 'link to any page', 'mcp_tools use menus']);
    $service = $this->container->get('mcp_tools_menus.menu');
    $a = $service->addMenuLink('nav', 'A', 'internal:/')['data'];
    $b = $service->addMenuLink('nav', 'B', 'internal:/', ['parent' => $a['plugin_id']])['data'];
    $c = $service->addMenuLink('nav', 'C', 'internal:/', ['parent' => $b['plugin_id']])['data'];
    foreach ([$b, $c] as $under) {
      $result = $service->updateMenuLink((int) $a['id'], ['parent' => $under['plugin_id']]);
      $this->assertFalse($result['success'], json_encode($result));
    }
    $this->container->get('entity_type.manager')->getStorage('menu_link_content')->resetCache();
    $this->assertSame('', (string) MenuLinkContent::load($a['id'])->getParentId());
    // Another way round it is moved as before.
    $this->assertTrue($service->updateMenuLink((int) $c['id'], ['parent' => $a['plugin_id']])['success']);
  }

  /**
   * A disabled menu link is shown to who manages menus, and no one else.
   */
  public function testADisabledMenuLinkIsForMenuManagers(): void {
    $this->container->get('entity_type.manager')->getStorage('menu')->create(['id' => 'nav', 'label' => 'Nav'])->save();
    MenuLinkContent::create(['title' => 'Coming soon', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'nav', 'enabled' => FALSE])->save();
    MenuLinkContent::create(['title' => 'Home', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'nav'])->save();
    $tree = json_encode($this->container->get('mcp_tools.menu')->getMenuTree('nav'));
    $this->assertStringContainsString('Home', $tree);
    $this->assertStringNotContainsString('Coming soon', $tree);
    $this->act(['administer menu', 'mcp_tools use structure']);
    $this->assertStringContainsString('Coming soon', json_encode($this->container->get('mcp_tools.menu')->getMenuTree('nav')));
  }

  /**
   * The list of recent calls names no content the user may not see.
   */
  public function testRecentCallsNameNoHiddenContent(): void {
    $caller = $this->container->get('current_user')->getAccount();
    $change = function (string $title, int $status): void {
      $context = $this->container->get('mcp_tools.tool_call_context');
      $context->enter();
      try {
        Node::create(['type' => 'article', 'title' => $title, 'status' => $status, 'uid' => 1])->save();
      }
      finally {
        $context->leave();
      }
    };
    $this->setCurrentUser(User::load(1));
    $change('Merger plan', 0);
    $change('Open news', 1);
    $this->setCurrentUser($caller);
    $undo = $this->container->get('mcp_tools_undo.undo');
    $result = json_encode($undo->recent());
    $this->assertStringContainsString('Open news', $result);
    $this->assertStringNotContainsString('Merger', $result);
    // Who may see the list under Reports sees it there with every name.
    $this->act(['access content', 'mcp_tools use undo', 'view mcp tool calls']);
    $this->assertStringContainsString('Merger', json_encode($undo->recent()));
  }

  /**
   * A mode chosen on the settings form is applied.
   */
  public function testAChosenModeIsApplied(): void {
    $this->act(['administer site configuration', 'mcp_tools administer']);
    $this->config('mcp_tools.settings')->set('mode', 'custom')->set('rate_limiting.enabled', FALSE)->save();
    // As a browser sends it: the mode changed, the rest as the form showed.
    $state = (new FormState())->setValues(['mode' => 'production', 'allowed_hosts' => "localhost\n\nexample.com"]);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $state);
    $this->assertSame([], $state->getErrors());
    $config = $this->config('mcp_tools.settings');
    $this->assertSame('production', $config->get('mode'));
    $this->assertTrue($config->get('access.read_only_mode'));
    $this->assertSame(['read'], $config->get('access.allowed_scopes'));
    $this->assertTrue($config->get('rate_limiting.enabled'));
    $this->assertSame(10, $config->get('rate_limiting.max_writes_per_minute'));
    $this->assertSame(['localhost', 'example.com'], $config->get('allowed_hosts'), 'A list without gaps.');

    // Saved again with the mode as it is, a setting changed by hand holds.
    $state = (new FormState())->setValues(['mode' => 'production', 'max_writes_per_minute' => 25]);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $state);
    $this->assertSame(25, $this->config('mcp_tools.settings')->get('rate_limiting.max_writes_per_minute'));
    $this->assertTrue($this->config('mcp_tools.settings')->get('access.read_only_mode'));
  }

  /**
   * A password in an address stays out of the log lines a tool gives.
   */
  public function testALogLineGivesNoPassword(): void {
    $log = $this->container->get('logger.factory')->get('mailer');
    $log->error('Failed: @message', ['@message' => 'Connection to smtp://shop:hunter2@mail.example.com refused']);
    $log->error('Failed: smtp://shop:hunter2@mail.example.com refused');
    $log->error('Failed: https://api.example.com/v1?api_key=hunter2&page=3');
    $said = json_encode($this->container->get('mcp_tools.watchdog_analyzer')->getRecentErrors());
    $this->assertStringContainsString('mail.example.com', $said);
    $this->assertStringContainsString('page=3', $said);
    $this->assertStringNotContainsString('hunter2', $said);
  }

}
