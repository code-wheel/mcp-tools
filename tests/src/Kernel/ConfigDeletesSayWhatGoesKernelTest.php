<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\user\Entity\Role;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\block\Entity\Block;
use Drupal\comment\Entity\Comment;
use Drupal\comment\Entity\CommentType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\system\Entity\Menu;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;

/**
 * A tool that deletes config says what other config goes with it.
 *
 * Config that depends on what is deleted is deleted too, or changed: a
 * block of a view with the view, a block of a menu with the menu, and a
 * view that lists one content type with that content type. Drupal's own
 * delete forms list it before a person says yes. The tools said nothing.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ConfigDeletesSayWhatGoesKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'views', 'block', 'menu_link_content', 'link', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_views', 'mcp_tools_menus', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'menu_link_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'views', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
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
   * The names an answer gives for what went with a delete.
   */
  private static function alsoDeleted(array $result): array {
    return (array) ($result['data']['also_deleted'] ?? $result['also_deleted'] ?? []);
  }

  /**
   * A view, and the block of it that is placed.
   */
  public function testAViewAndItsBlock(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $made = $this->container->get('mcp_tools_views.views')->createContentListView('pages', 'Pages', 'page', ['block' => TRUE]);
    $this->assertTrue($made['success'], json_encode($made));
    $display = array_key_first(array_filter(View::load('pages')->get('display'), static fn(array $d): bool => $d['display_plugin'] === 'block'));
    $this->assertNotNull($display, 'The view has no block display: this test no longer shows what it is for.');
    Block::create(['id' => 'pages_block', 'theme' => 'stark', 'region' => 'content', 'plugin' => "views_block:pages-$display"])->save();

    // The person who is asked before the delete sees it first.
    $tools = $this->container->get('plugin.manager.tool');
    $reason = $tools->createInstance('mcp_delete_view')->reasonToAsk(['id' => 'pages']);
    $this->assertStringContainsString('block.block.pages_block', (string) $reason, 'The question before the delete of a view does not name its placed block.');
    $this->assertNull($tools->createInstance('mcp_delete_view')->reasonToAsk(['id' => 'no_such_view']));

    $result = $this->container->get('mcp_tools_views.views')->deleteView('pages');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertNull(Block::load('pages_block'), 'Drupal no longer deletes a view\'s block with the view: this test no longer shows what it is for.');
    $this->assertContains('block.block.pages_block', self::alsoDeleted($result), 'A placed block went with the view, and the answer does not say so: ' . json_encode($result));
    $this->assertStringContainsString('block.block.pages_block', (string) ($result['data']['message'] ?? $result['message'] ?? ''));
  }

  /**
   * A content type, and the view that lists it.
   */
  public function testAContentTypeAndTheViewOfIt(): void {
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    $made = $this->container->get('mcp_tools_views.views')->createContentListView('news_list', 'News', 'news');
    $this->assertTrue($made['success'], json_encode($made));

    $reason = (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_content_type')->reasonToAsk(['id' => 'news']);
    $this->assertStringContainsString('views.view.news_list', $reason, 'The question before the delete of a content type does not name the view that goes with it.');
    // The type's own fields and displays are what deleting it means: they
    // are not listed among what else goes.
    $this->assertStringNotContainsString('core.entity_view_display.node.news', $reason);

    $result = $this->container->get('mcp_tools_structure.content_type')->deleteContentType('news');
    $this->assertTrue($result['success'], json_encode($result));
    if (View::load('news_list') === NULL) {
      $this->assertContains('views.view.news_list', self::alsoDeleted($result), 'The view that lists the content type was deleted with it, and the answer does not say so: ' . json_encode($result));
    }
    else {
      $this->assertContains('views.view.news_list', (array) ($result['data']['changed'] ?? []), 'The view that lists the content type was changed with it, and the answer does not say so: ' . json_encode($result));
    }
  }

  /**
   * A menu, and the block of it that is placed.
   */
  public function testAMenuAndItsBlock(): void {
    Menu::create(['id' => 'side', 'label' => 'Side'])->save();
    Block::create(['id' => 'side_menu', 'theme' => 'stark', 'region' => 'content', 'plugin' => 'system_menu_block:side'])->save();

    $reason = (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_menus_delete_menu')->reasonToAsk(['id' => 'side']);
    $this->assertStringContainsString('block.block.side_menu', $reason, 'The question before the delete of a menu does not name its placed block.');

    $result = $this->container->get('mcp_tools_menus.menu')->deleteMenu('side');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertNull(Block::load('side_menu'), 'Drupal no longer deletes a menu\'s block with the menu: this test no longer shows what it is for.');
    $this->assertContains('block.block.side_menu', self::alsoDeleted($result), 'A placed block went with the menu, and the answer does not say so: ' . json_encode($result));
  }

  /**
   * What Drupal makes for every role and takes away with it is not named.
   *
   * Two actions ("add the role", "remove the role") go with every role.
   * Named in the question, they were all it said, in place of the tool's
   * name and that it is destructive.
   */
  public function testARolesOwnActionsAreNotNamed(): void {
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    $this->assertNull($this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_role')->reasonToAsk(['id' => 'builder']));
    $result = $this->container->get('mcp_tools_structure.role')->deleteRole('builder');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame([], $result['data']['also_deleted']);
  }

  /**
   * A role with a permission of the content type stays, without it.
   *
   * Asking what goes changed the role in the cache (the question was not a
   * dry run): the delete that followed found a role it could no longer put
   * right and deleted it. Found by the review of 2026-12-02.
   */
  public function testARoleWithThePermissionOfATypeStays(): void {
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    $role = Role::create(['id' => 'editor', 'label' => 'Editor']);
    $role->grantPermission('create news content')->grantPermission('access content')->save();
    $this->assertContains('node.type.news', Role::load('editor')->getDependencies()['config'] ?? [], 'A role no longer depends on the type of its permission: this test no longer shows what it is for.');

    // Asked, and not gone through with: the role is as it was.
    $reason = (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_content_type')->reasonToAsk(['id' => 'news']);
    $this->assertStringContainsString('user.role.editor', $reason);
    $this->assertTrue(Role::load('editor')->hasPermission('create news content'), 'The question alone took the permission from the role.');

    $result = $this->container->get('mcp_tools_structure.content_type')->deleteContentType('news');
    $this->assertTrue($result['success'], json_encode($result));
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    $role = Role::load('editor');
    $this->assertNotNull($role, 'The role was deleted with the content type: ' . json_encode($result));
    $this->assertSame(['access content'], $role->getPermissions());
    $this->assertContains('user.role.editor', $result['data']['changed']);
    $this->assertNotContains('user.role.editor', $result['data']['also_deleted']);
  }

  /**
   * A view of a field goes with the field's storage, and it says so.
   *
   * A view depends on a field's storage, not on the field. Drupal deletes
   * the storage with its last field, and the view then.
   */
  public function testAViewOfAFieldGoesWithTheLastField(): void {
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'news', 'label' => 'Note'])->save();
    View::create([
      'id' => 'notes',
      'label' => 'Notes',
      'base_table' => 'node_field_data',
      'display' => ['default' => ['id' => 'default', 'display_plugin' => 'default', 'display_title' => 'Default', 'position' => 0, 'display_options' => []]],
      'dependencies' => ['enforced' => ['config' => ['field.storage.node.field_note']]],
    ])->save();

    $reason = (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_field')->reasonToAsk(['entity_type' => 'node', 'bundle' => 'news', 'field_name' => 'field_note']);
    $this->assertStringContainsString('views.view.notes', $reason, 'The question before the delete of a last field does not name the view of it.');

    $result = $this->container->get('mcp_tools_structure.field')->deleteField('node', 'news', 'field_note');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertNull(View::load('notes'), 'Drupal no longer deletes a view with the storage of its field: this test no longer shows what it is for.');
    $this->assertContains('views.view.notes', $result['data']['also_deleted'], json_encode($result));
    $this->assertNotContains('field.storage.node.field_note', $result['data']['also_deleted']);
  }

  /**
   * The question says how much content goes, not only which config.
   *
   * It named the config that goes with a type, field, menu or role, and said
   * nothing of the content items, values, links and accounts.
   */
  public function testTheQuestionCountsTheContent(): void {
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'news', 'label' => 'Note'])->save();
    foreach (['One', 'Two'] as $title) {
      Node::create(['type' => 'news', 'title' => $title, 'field_note' => 'a note'])->save();
    }
    Menu::create(['id' => 'side', 'label' => 'Side'])->save();
    MenuLinkContent::create(['menu_name' => 'side', 'title' => 'A link', 'link' => ['uri' => 'internal:/']])->save();
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    $this->createUser()->addRole('builder')->save();

    $ask = fn(string $tool, array $arguments): string => (string) $this->container->get('plugin.manager.tool')->createInstance($tool)->reasonToAsk($arguments);
    $this->assertStringContainsString('2 content item(s)', $ask('mcp_structure_delete_content_type', ['id' => 'news', 'force' => TRUE]));
    $this->assertStringContainsString('refused', $ask('mcp_structure_delete_content_type', ['id' => 'news']));
    // The name as the service takes it, without "field_".
    $this->assertStringContainsString('2 stored revision(s)', $ask('mcp_structure_delete_field', ['bundle' => 'news', 'field_name' => 'note']));
    $this->assertStringContainsString('1 menu link(s)', $ask('mcp_menus_delete_menu', ['id' => 'side']));
    $this->assertStringContainsString('1 account(s)', $ask('mcp_structure_delete_role', ['id' => 'builder']));

    // No number for a user Drupal would refuse the delete.
    $this->setUpCurrentUser([], []);
    $this->assertStringNotContainsString('account(s)', $ask('mcp_structure_delete_role', ['id' => 'builder']));
  }

  /**
   * Comments on other types are not told as content that goes.
   *
   * A type without content whose comment field another type has too: the
   * comments were counted as its content, and the question said that the
   * call is refused without force. It went through.
   */
  public function testTheQuestionTellsCommentsFromContent(): void {
    $this->enableModules(['comment']);
    $this->installEntitySchema('comment');
    $this->installSchema('comment', ['comment_entity_statistics']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    CommentType::create(['id' => 'comment', 'label' => 'Comment', 'target_entity_type_id' => 'node'])->save();
    FieldStorageConfig::create(['field_name' => 'field_talk', 'entity_type' => 'node', 'type' => 'comment', 'settings' => ['comment_type' => 'comment']])->save();
    foreach (['news', 'empty'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
      FieldConfig::create(['field_name' => 'field_talk', 'entity_type' => 'node', 'bundle' => $type, 'label' => 'Comments'])->save();
    }
    $node = Node::create(['type' => 'news', 'title' => 'One']);
    $node->save();
    foreach ([1, 2, 3] as $n) {
      Comment::create(['entity_type' => 'node', 'entity_id' => $node->id(), 'field_name' => 'field_talk', 'comment_type' => 'comment', 'subject' => "No $n", 'status' => 1])->save();
    }

    $ask = fn(array $arguments): string => (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_content_type')->reasonToAsk($arguments);
    $this->assertSame('', $ask(['id' => 'empty']));
    $this->assertStringContainsString('1 content item(s) of this type are deleted with it, with their comments', $ask(['id' => 'news', 'force' => TRUE]));
    $this->assertStringContainsString('It has 1 content item(s)', $ask(['id' => 'news']));
    $field = (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_delete_field')->reasonToAsk(['entity_type' => 'node', 'bundle' => 'empty', 'field_name' => 'field_talk']);
    $this->assertStringContainsString('3 comment(s) are in comment fields of this name', $field);

    // And so it goes.
    $types = $this->container->get('mcp_tools_structure.content_type');
    $this->assertSame(1, $types->deleteContentType('news')['content_count'] ?? NULL);
    $result = $types->deleteContentType('empty');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertCount(3, Comment::loadMultiple(), 'Drupal now deletes the comments of other types with a comment field: the question has to say so.');
    $result = $types->deleteContentType('news', TRUE);
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame([], Comment::loadMultiple());
  }

}
