<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\Entity\Term;
use Drupal\media\Entity\MediaType;
use Drupal\block\Entity\Block;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\NodeType;
use Drupal\system\Entity\Menu;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\views\Entity\View;

/**
 * The menu, view, image style, block, role, field, taxonomy, Layout Builder
 * and content type tools ask Drupal.
 *
 * They asked the connection's scope and the tool permission ("mcp_tools
 * use menus"), and nothing of Drupal's own access ("administer menu"): a
 * role with the tool permission did through a tool what it may not do on
 * the site. Where the tools follow entity access, each write asks Drupal
 * now, as the content tools do.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ConfigToolsFollowDrupalAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'field_ui', 'filter', 'text', 'node', 'views', 'views_ui', 'block', 'image', 'file', 'link',
    'menu_link_content', 'taxonomy', 'layout_discovery', 'layout_builder', 'dblog', 'update', 'tool', 'mcp_tools',
    'mcp_tools_menus', 'mcp_tools_views', 'mcp_tools_image_styles', 'mcp_tools_blocks', 'mcp_tools_structure',
    'mcp_tools_layout_builder', 'media', 'mcp_tools_media',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'menu_link_content', 'file', 'taxonomy_term', 'media'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'views', 'image', 'media', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    // User 1 is neither of the users below.
    $this->createUser();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Note'])->save();
    Menu::create(['id' => 'side', 'label' => 'Side'])->save();
    // A menu to delete. Not the one whose link is deleted first: in a kernel
    // test core cannot delete a menu after one of its links went (its tree
    // keeps the link), with or without the tools.
    Menu::create(['id' => 'spare', 'label' => 'Spare'])->save();
    // A type with Layout Builder on, for the layout writes.
    NodeType::create(['type' => 'landing', 'name' => 'Landing'])->save();
    $this->container->get('entity_display.repository')->getViewDisplay('node', 'landing')->enableLayoutBuilder()->save();
    MenuLinkContent::create(['title' => 'Home', 'menu_name' => 'side', 'link' => ['uri' => 'internal:/']])->save();
    View::create([
      'id' => 'pages',
      'label' => 'Pages',
      'base_table' => 'node_field_data',
      'display' => ['default' => ['id' => 'default', 'display_plugin' => 'default', 'display_title' => 'Default', 'position' => 0, 'display_options' => [
        // A view Views takes on save: the rows are the content itself.
        'style' => ['type' => 'default'],
        'row' => ['type' => 'entity:node', 'options' => ['view_mode' => 'teaser']],
      ]]],
    ])->save();
    $style = ImageStyle::create(['name' => 'small', 'label' => 'Small']);
    $style->addImageEffect(['id' => 'image_scale', 'data' => ['width' => 100, 'height' => 100, 'upscale' => FALSE], 'weight' => 0]);
    $style->save();
    Block::create(['id' => 'stark_powered', 'theme' => 'stark', 'region' => 'content', 'plugin' => 'system_powered_by_block'])->save();
    Role::create(['id' => 'editor', 'label' => 'Editor'])->grantPermission('access content')->save();
    Vocabulary::create(['vid' => 'topics', 'name' => 'Topics'])->save();
    Term::create(['vid' => 'topics', 'name' => 'First'])->save();
    MediaType::create(['id' => 'doc', 'label' => 'Doc', 'source' => 'file', 'source_configuration' => ['source_field' => '']])->save();
  }

  /**
   * Calls one write: [what it is, the call].
   *
   * @return array<string, callable>
   *   The writes, by name.
   */
  private function writes(): array {
    $c = $this->container;
    $link = (int) current(MenuLinkContent::loadMultiple())->id();
    $effect = (string) array_key_first(ImageStyle::load('small')->getEffects()->getConfiguration());
    return [
      'create a menu' => fn() => $c->get('mcp_tools_menus.menu')->createMenu('footer2', 'Footer 2'),
      'add a menu link' => fn() => $c->get('mcp_tools_menus.menu')->addMenuLink('side', 'About', 'internal:/'),
      'change a menu link' => fn() => $c->get('mcp_tools_menus.menu')->updateMenuLink($link, ['title' => 'Taken']),
      'delete a menu link' => fn() => $c->get('mcp_tools_menus.menu')->deleteMenuLink($link),
      'delete a menu' => fn() => $c->get('mcp_tools_menus.menu')->deleteMenu('spare'),
      'create a view' => fn() => $c->get('mcp_tools_views.views')->createView('taken', 'Taken'),
      'change a view' => fn() => $c->get('mcp_tools_views.views')->updateView('pages', ['label' => 'Taken']),
      'switch a view off' => fn() => $c->get('mcp_tools_views.views')->setViewStatus('pages', FALSE),
      'add a display to a view' => fn() => $c->get('mcp_tools_views.views')->addDisplay('pages', 'page', ['path' => 'taken']),
      'delete a view' => fn() => $c->get('mcp_tools_views.views')->deleteView('pages'),
      'create an image style' => fn() => $c->get('mcp_tools_image_styles.image_style_service')->createImageStyle('taken', 'Taken'),
      'add an image effect' => fn() => $c->get('mcp_tools_image_styles.image_style_service')->addImageEffect('small', 'image_desaturate'),
      'remove an image effect' => fn() => $c->get('mcp_tools_image_styles.image_style_service')->removeImageEffect('small', $effect),
      'delete an image style' => fn() => $c->get('mcp_tools_image_styles.image_style_service')->deleteImageStyle('small', TRUE),
      'place a block' => fn() => $c->get('mcp_tools_blocks.block')->placeBlock('system_powered_by_block', 'content', ['id' => 'taken']),
      'configure a block' => fn() => $c->get('mcp_tools_blocks.block')->configureBlock('stark_powered', ['label' => 'Taken']),
      'remove a block' => fn() => $c->get('mcp_tools_blocks.block')->removeBlock('stark_powered'),
      'create a role' => fn() => $c->get('mcp_tools_structure.role')->createRole('taken', 'Taken'),
      'grant a permission' => fn() => $c->get('mcp_tools_structure.role')->grantPermissions('editor', ['access user profiles']),
      'revoke a permission' => fn() => $c->get('mcp_tools_structure.role')->revokePermissions('editor', ['access content']),
      'delete a role' => fn() => $c->get('mcp_tools_structure.role')->deleteRole('editor'),
      'add a field' => fn() => $c->get('mcp_tools_structure.field')->addField('node', 'page', 'taken', 'string', 'Taken'),
      'set how a field is shown' => fn() => $c->get('mcp_tools_structure.field')->setFieldDisplay('node', 'page', 'field_note', 'default', ['hidden' => TRUE]),
      'set how a field is edited' => fn() => $c->get('mcp_tools_structure.field')->setFieldWidget('node', 'page', 'field_note', 'default', ['hidden' => TRUE]),
      'delete a field' => fn() => $c->get('mcp_tools_structure.field')->deleteField('node', 'page', 'field_note'),
      'create a vocabulary' => fn() => $c->get('mcp_tools_structure.taxonomy')->createVocabulary('taken', 'Taken'),
      'create a term' => fn() => $c->get('mcp_tools_structure.taxonomy')->createTerm('topics', 'Taken'),
      'change a term' => fn() => $c->get('mcp_tools_structure.taxonomy')->updateTerm((int) current(Term::loadMultiple())->id(), ['name' => 'Renamed']),
      'switch Layout Builder on' => fn() => $c->get('mcp_tools_layout_builder.layout_builder')->enableLayoutBuilder('node', 'page'),
      'add a layout section' => fn() => $c->get('mcp_tools_layout_builder.layout_builder')->addSection('node', 'landing', 'layout_onecol', 0),
      'allow custom layouts' => fn() => $c->get('mcp_tools_layout_builder.layout_builder')->allowCustomLayouts('node', 'landing', TRUE),
      'switch Layout Builder off' => fn() => $c->get('mcp_tools_layout_builder.layout_builder')->disableLayoutBuilder('node', 'landing'),
      'delete a media type' => fn() => $c->get('mcp_tools_media.media')->deleteMediaType('doc'),
      'create a media type' => fn() => $c->get('mcp_tools_media.media')->createMediaType('taken', 'Taken', 'image'),
      'create a content type' => fn() => $c->get('mcp_tools_structure.content_type')->createContentType('taken', 'Taken'),
      // Last: the calls above use it.
      'delete a content type' => fn() => $c->get('mcp_tools_structure.content_type')->deleteContentType('page'),
    ];
  }

  /**
   * The config as it stands, to see that a refused call changed nothing.
   */
  private function snapshot(): array {
    $names = $this->container->get('config.storage')->listAll();
    sort($names);
    $all = [];
    foreach ($names as $name) {
      // Logs and caches of the call, not what the call is about.
      if (!str_starts_with($name, 'dblog.') && !str_starts_with($name, 'mcp_tools.')) {
        $all[$name] = $this->container->get('config.storage')->read($name);
      }
    }
    return ['config' => $all, 'links' => array_map(static fn($l) => $l->getTitle(), MenuLinkContent::loadMultiple())];
  }

  /**
   * Without Drupal's own permission every write is refused, and none lands.
   */
  public function testWithoutDrupalsPermissionNothingChanges(): void {
    $this->assertTrue((bool) $this->config('mcp_tools.settings')->get('access.entity_access'), 'A new site no longer has entity access on: this test no longer shows what it is for.');
    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $before = $this->snapshot();
    foreach ($this->writes() as $what => $call) {
      $result = $call();
      $this->assertFalse($result['success'] ?? TRUE, "A user without Drupal's permission could $what: " . json_encode($result));
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "To $what was refused for another reason than Drupal's access: " . json_encode($result));
    }
    $this->assertEquals($before, $this->snapshot(), 'A refused call changed something.');
  }

  /**
   * With Drupal's own permissions the same writes go through.
   */
  public function testWithDrupalsPermissionsTheWritesGoThrough(): void {
    $this->setCurrentUser($this->createUser([
      'access content', 'administer menu', 'administer views', 'administer image styles', 'administer blocks',
      'administer permissions', 'administer node fields', 'administer node display', 'administer node form display',
      'administer taxonomy', 'create terms in topics', 'edit terms in topics', 'administer content types', 'administer media types',
      'configure any layout', 'link to any page',
    ]));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    foreach ($this->writes() as $what => $call) {
      $result = $call();
      $this->assertTrue($result['success'] ?? FALSE, "A user with Drupal's permission could not $what: " . json_encode($result));
    }
  }

  /**
   * A menu link goes only where the user may link: core's link field rule.
   *
   * "link to any page", or access to the page linked to. The tools set any
   * target a valid URI named (found by the review of 2026-12-02).
   */
  public function testAMenuLinkGoesOnlyWhereTheUserMayLink(): void {
    $this->setCurrentUser($this->createUser(['access content', 'administer menu']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $menus = $this->container->get('mcp_tools_menus.menu');
    $refused = $menus->addMenuLink('side', 'Settings', 'internal:/admin/config/system/cron');
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'A link to a page the user may not reach was made: ' . json_encode($refused));
    $link = (int) current(MenuLinkContent::loadMultiple())->id();
    $changed = $menus->updateMenuLink($link, ['uri' => 'internal:/admin/config/system/cron']);
    $this->assertSame('ACCESS_DENIED', $changed['code'] ?? NULL, 'A link was turned to a page the user may not reach: ' . json_encode($changed));
    $this->assertSame('internal:/', MenuLinkContent::load($link)->get('link')->uri);
    $this->assertTrue($menus->addMenuLink('side', 'Home again', 'internal:/')['success']);
  }

  /**
   * Changing a layout also needs "configure any layout", as Layout Builder.
   */
  public function testALayoutChangeNeedsConfigureAnyLayout(): void {
    $this->setCurrentUser($this->createUser(['access content', 'administer node display']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $layouts = $this->container->get('mcp_tools_layout_builder.layout_builder');
    $section = $layouts->addSection('node', 'landing', 'layout_onecol', 0);
    $this->assertSame('ACCESS_DENIED', $section['code'] ?? NULL, 'A layout was changed without "configure any layout": ' . json_encode($section));
    $this->assertStringContainsString('configure any layout', $section['error']);
  }

}
