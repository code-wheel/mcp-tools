<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\comment\Entity\Comment;
use Drupal\comment\Entity\CommentType;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\Section;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\system\Entity\Menu;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;

/**
 * Config-only mode holds for content a config change deletes with it.
 *
 * Deleting some config deletes content too, by Drupal's own cascade: a
 * content type with force its nodes, a field its values, a role is taken
 * off its users, a menu takes its links, custom layouts switched off take
 * every layout. These ran in config-only mode as config changes.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ContentAtStakeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'comment', 'link', 'menu_link_content', 'layout_discovery', 'layout_builder', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure', 'mcp_tools_menus', 'mcp_tools_layout_builder', 'mcp_tools_undo'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('comment');
    $this->installSchema('comment', ['comment_entity_statistics']);
    $this->installEntitySchema('mcp_tool_call');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_undo']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write', 'admin'])->save();
    foreach (['page', 'empty'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
    foreach (['field_note', 'field_unused'] as $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'label' => $name])->save();
    }
    Node::create(['type' => 'page', 'title' => 'Kept', 'field_note' => 'A value'])->save();
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    Role::create(['id' => 'unused', 'label' => 'Unused'])->save();
    $this->createUser([], 'holder', FALSE, ['roles' => ['editor']]);
    foreach (['links', 'no_links'] as $menu) {
      Menu::create(['id' => $menu, 'label' => $menu])->save();
    }
    MenuLinkContent::create(['title' => 'A link', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'links'])->save();
  }

  /**
   * Turns config-only mode on, with content allowed or not.
   */
  private function configOnly(bool $content = FALSE): void {
    $this->config('mcp_tools.settings')
      ->set('access.config_only_mode', TRUE)
      ->set('access.config_only_allowed_write_kinds', $content ? ['config', 'content'] : ['config'])
      ->save();
  }

  /**
   * How many of an entity type there are.
   */
  private function howMany(string $entityTypeId): int {
    return (int) $this->container->get('entity_type.manager')->getStorage($entityTypeId)->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Each delete is refused while it would take content, and runs without.
   */
  public function testConfigDeletesThatTakeContent(): void {
    $types = $this->container->get('mcp_tools_structure.content_type');
    $fields = $this->container->get('mcp_tools_structure.field');
    $roles = $this->container->get('mcp_tools_structure.role');
    $menus = $this->container->get('mcp_tools_menus.menu');
    $this->configOnly();

    $refused = [
      'content type with force' => fn() => $types->deleteContentType('page', TRUE),
      'field with values' => fn() => $fields->deleteField('node', 'page', 'field_note'),
      'role with users' => fn() => $roles->deleteRole('editor'),
      'menu with links' => fn() => $menus->deleteMenu('links'),
    ];
    foreach ($refused as $what => $call) {
      $result = $call();
      $this->assertFalse($result['success'], $what);
      $this->assertStringContainsString('config-only', (string) ($result['error'] ?? ''), $what);
    }
    $this->assertSame(1, $this->howMany('node'));
    $this->assertNotNull(FieldConfig::loadByName('node', 'page', 'field_note'));
    $this->assertNotNull(Role::load('editor'));
    $this->assertSame(1, $this->howMany('menu_link_content'));

    // Nothing at stake: config as before.
    foreach ([
      'empty type' => fn() => $types->deleteContentType('empty'),
      'field without values' => fn() => $fields->deleteField('node', 'page', 'field_unused'),
      'role nobody has' => fn() => $roles->deleteRole('unused'),
      'menu without links' => fn() => $menus->deleteMenu('no_links'),
    ] as $what => $call) {
      $this->assertTrue($call()['success'], $what);
    }

    // With content allowed, the content goes too.
    $this->configOnly(TRUE);
    $this->assertTrue($types->deleteContentType('page', TRUE)['success']);
    $this->assertSame(0, $this->howMany('node'));
  }

  /**
   * Custom layouts are not switched off while there are any.
   */
  public function testCustomLayoutsStayInConfigOnlyMode(): void {
    $layouts = $this->container->get('mcp_tools_layout_builder.layout_builder');
    $this->assertTrue($layouts->enableLayoutBuilder('node', 'page')['success']);
    $this->assertTrue($layouts->allowCustomLayouts('node', 'page', TRUE)['success']);
    $node = Node::create(['type' => 'page', 'title' => 'Own layout']);
    $node->set('layout_builder__layout', [Section::fromArray(['layout_id' => 'layout_onecol', 'components' => []])]);
    $node->save();

    $this->configOnly();
    $this->assertFalse($layouts->allowCustomLayouts('node', 'page', FALSE)['success']);
    $this->assertFalse($layouts->disableLayoutBuilder('node', 'page')['success']);
    $this->assertSame(1, $layouts->countCustomLayouts('node', 'page'));
  }

  /**
   * An undo that deletes config made in the call holds too.
   */
  public function testAnUndoThatTakesContent(): void {
    $context = $this->container->get('mcp_tools.tool_call_context');
    $context->enter();
    $call = (string) $context->getCorrelationId();
    try {
      NodeType::create(['type' => 'made_here', 'name' => 'Made here'])->save();
    }
    finally {
      $context->leave();
    }
    // Content of the new type, made later and not by the call.
    Node::create(['type' => 'made_here', 'title' => 'Written since'])->save();

    $this->configOnly();
    $undo = $this->container->get('mcp_tools_undo.undo');
    $result = $undo->undo($call);
    $this->assertFalse($result['success'], json_encode($result));
    $this->assertNotNull(NodeType::load('made_here'));
    $this->assertSame(2, $this->howMany('node'));
  }


  /**
   * A comment field takes the comments of every type with its name.
   *
   * Drupal deletes the comments of a comment field by entity type and field
   * name, not by bundle. Deleting a type with no nodes, or its comment
   * field, took the comments of every other type.
   */
  public function testCommentsOfOtherTypesCount(): void {
    $this->installConfig(['comment']);
    CommentType::create(['id' => 'comment', 'label' => 'Comment', 'target_entity_type_id' => 'node'])->save();
    FieldStorageConfig::create(['field_name' => 'comment', 'entity_type' => 'node', 'type' => 'comment', 'settings' => ['comment_type' => 'comment']])->save();
    foreach (['page', 'empty'] as $bundle) {
      FieldConfig::create(['field_name' => 'comment', 'entity_type' => 'node', 'bundle' => $bundle, 'label' => 'Comments'])->save();
    }
    $page = Node::create(['type' => 'page', 'title' => 'Commented']);
    $page->save();
    Comment::create(['entity_type' => 'node', 'entity_id' => $page->id(), 'field_name' => 'comment', 'comment_type' => 'comment', 'subject' => 'Kept'])->save();

    $this->configOnly();
    $this->assertFalse($this->container->get('mcp_tools_structure.content_type')->deleteContentType('empty')['success']);
    $this->assertFalse($this->container->get('mcp_tools_structure.field')->deleteField('node', 'empty', 'comment')['success']);
    $this->assertSame(1, $this->howMany('comment'));
  }

  /**
   * A value or a layout only in a draft revision counts.
   */
  public function testValuesOfDraftsCount(): void {
    $layouts = $this->container->get('mcp_tools_layout_builder.layout_builder');
    $this->assertTrue($layouts->enableLayoutBuilder('node', 'page')['success']);
    $this->assertTrue($layouts->allowCustomLayouts('node', 'page', TRUE)['success']);
    FieldStorageConfig::create(['field_name' => 'field_draft', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_draft', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Draft'])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Published']);
    $node->save();
    // A draft: a revision that is not the default one.
    $node->setNewRevision(TRUE);
    $node->isDefaultRevision(FALSE);
    $node->set('field_draft', 'Only in the draft');
    $node->set('layout_builder__layout', [Section::fromArray(['layout_id' => 'layout_onecol', 'components' => []])]);
    $node->save();

    $this->configOnly();
    $this->assertFalse($this->container->get('mcp_tools_structure.field')->deleteField('node', 'page', 'field_draft')['success']);
    $this->assertFalse($layouts->allowCustomLayouts('node', 'page', FALSE)['success']);
    $this->assertNotNull(FieldConfig::loadByName('node', 'page', 'field_draft'));
  }

}
