<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_menus\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A menu link to a path where nothing is says so.
 *
 * The same fault as the redirect tools had: a model knows a page by its
 * title, makes its path up, and the link is stored with "success".
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools_menus')]
final class MenuLinkTargetKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'link', 'menu_link_content', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_menus'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Node::create(['type' => 'page', 'title' => 'Pricing page', 'status' => 1])->save();
    $menus = $this->container->get('entity_type.manager')->getStorage('menu');
    if (!$menus->load('main')) {
      $menus->create(['id' => 'main', 'label' => 'Main'])->save();
    }
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A made-up path gets a warning, a real one none, an update too.
   */
  public function testATargetWhereNothingIsGetsAWarning(): void {
    $service = $this->container->get('mcp_tools_menus.menu');

    $made = $service->addMenuLink('main', 'Pricing', '/pricing-page');
    $this->assertTrue($made['success'], (string) ($made['error'] ?? ''));
    $this->assertArrayHasKey('warning', $made['data'], 'A link to a path where nothing is said success and nothing else.');
    $this->assertStringContainsString('/pricing-page', $made['data']['warning']);
    $this->assertStringContainsString('mcp_menus_update_menu_link', $made['data']['warning']);
    $this->assertStringContainsString($made['data']['warning'], $made['data']['message']);

    foreach (['/node/1', 'node/1', '<front>', 'https://example.com/x', 'entity:node/1'] as $n => $uri) {
      $ok = $service->addMenuLink('main', 'Fine ' . $n, $uri);
      $this->assertTrue($ok['success'], $uri . ': ' . ($ok['error'] ?? ''));
      $this->assertArrayNotHasKey('warning', $ok['data'], $uri . ' got: ' . ($ok['data']['warning'] ?? ''));
    }

    $updated = $service->updateMenuLink((int) $made['data']['id'], ['uri' => '/node/1']);
    $this->assertTrue($updated['success'], (string) ($updated['error'] ?? ''));
    $this->assertArrayNotHasKey('warning', $updated['data']);
    $updated = $service->updateMenuLink((int) $made['data']['id'], ['uri' => '/no/such/page']);
    $this->assertArrayHasKey('warning', $updated['data']);
    $updated = $service->updateMenuLink((int) $made['data']['id'], ['title' => 'Prices']);
    $this->assertArrayNotHasKey('warning', $updated['data'], 'A change of the title is not a change of the target.');
  }

  /**
   * A parent must exist and be in the same menu.
   *
   * Drupal put a link with an unknown parent at the top, and one with a
   * parent in another menu into that menu; the answer named the menu
   * that was asked.
   */
  public function testAParentMustBeThere(): void {
    $service = $this->container->get('mcp_tools_menus.menu');
    $this->container->get('entity_type.manager')->getStorage('menu')->create(['id' => 'probe_menu', 'label' => 'Probe menu'])->save();
    $top = $service->addMenuLink('main', 'Top', '/node/1');
    $this->assertFalse($service->addMenuLink('main', 'Child', '/node/1', ['parent' => '999'])['success'], 'A parent that does not exist was taken.');
    $this->assertFalse($service->addMenuLink('probe_menu', 'Child', '/node/1', ['parent' => $top['data']['plugin_id']])['success'], 'A parent in another menu was taken.');
    $child = $service->addMenuLink('main', 'Child', '/node/1', ['parent' => (string) $top['data']['id']]);
    $this->assertTrue($child['success'], (string) ($child['error'] ?? ''));
    $this->assertSame($top['data']['plugin_id'], \Drupal\menu_link_content\Entity\MenuLinkContent::load($child['data']['id'])->getParentId());
  }

  /**
   * A parent of 0 is refused, through the tool as a model calls it.
   *
   * It was passed over as empty: the link went to the top, the answer had
   * no warning, and the model believed the link sat under the one it
   * meant (framework run of 2026-11-27).
   */
  public function testAParentOfZeroIsRefused(): void {
    $this->container->get('mcp_tools_menus.menu')->addMenuLink('main', 'Guides', '/node/1');
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_menus_add_menu_link');
    foreach (['menu' => 'main', 'title' => 'About', 'uri' => 'internal:/node/1', 'parent' => 0, 'weight' => 1] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertFalse($tool->getResult()->isSuccess(), 'A link with parent 0 was added at the top, with no word.');
    $this->assertStringContainsString('mcp_tools_get_menu_tree', (string) $tool->getResult()->getMessage());
    $titles = array_map(static fn($link) => $link->label(), $this->container->get('entity_type.manager')->getStorage('menu_link_content')->loadMultiple());
    $this->assertNotContains('About', $titles);
  }

  /**
   * The tree gives what a parent is given as, so a model can use it.
   *
   * A wrong parent is refused with "Give the plugin_id ... or its id", and
   * the tree showed neither: a model could only guess.
   */
  public function testTheTreeGivesTheIdOfAParent(): void {
    $links = $this->container->get('mcp_tools_menus.menu');
    $this->assertTrue($links->addMenuLink('main', 'About', '/node/1')['success']);

    $tree = $this->container->get('mcp_tools.menu')->getMenuTree('main');
    $about = current(array_filter($tree['tree'], fn($item) => $item['title'] === 'About'));
    $this->assertIsArray($about, json_encode($tree));
    $this->assertStringStartsWith('menu_link_content:', $about['plugin_id']);
    $this->assertIsInt($about['id']);

    foreach (['plugin_id', 'id'] as $n => $key) {
      $child = $links->addMenuLink('main', 'Team ' . $n, '/node/1', ['parent' => (string) $about[$key]]);
      $this->assertTrue($child['success'], $key . ': ' . (string) ($child['error'] ?? ''));
    }
    $tree = $this->container->get('mcp_tools.menu')->getMenuTree('main');
    $about = current(array_filter($tree['tree'], fn($item) => $item['title'] === 'About'));
    $this->assertSame(['Team 0', 'Team 1'], array_column($about['children'], 'title'));
  }

  /**
   * The update takes parent and enabled, and refuses a key it does not read.
   *
   * It read five keys and ignored the rest: {"parent": ...} and
   * {"enabled": false} changed nothing, and it said the link was updated.
   */
  public function testTheUpdateMovesAndHidesALinkAndRefusesOtherKeys(): void {
    $links = $this->container->get('mcp_tools_menus.menu');
    $about = $links->addMenuLink('main', 'About', '/node/1')['data'];
    $team = $links->addMenuLink('main', 'Team', '/node/1')['data'];
    $storage = $this->container->get('entity_type.manager')->getStorage('menu_link_content');

    $refused = $links->updateMenuLink((int) $team['id'], ['url' => '/node/1']);
    $this->assertFalse($refused['success'], 'A key the update does not read was ignored with success.');
    $this->assertStringContainsString('not url', $refused['error']);

    $moved = $links->updateMenuLink((int) $team['id'], ['parent' => (string) $about['id'], 'enabled' => FALSE]);
    $this->assertTrue($moved['success'], (string) ($moved['error'] ?? ''));
    $storage->resetCache();
    $link = $storage->load($team['id']);
    $this->assertSame($storage->load($about['id'])->getPluginId(), $link->getParentId());
    $this->assertFalse($link->isEnabled());

    $this->assertFalse($links->updateMenuLink((int) $team['id'], ['parent' => 'menu_link_content:nope'])['success']);
    $top = $links->updateMenuLink((int) $team['id'], ['parent' => '']);
    $this->assertTrue($top['success'], (string) ($top['error'] ?? ''));
    $storage->resetCache();
    $this->assertSame('', $storage->load($team['id'])->getParentId());
  }

  /**
   * A new menu's answer gives the block to place it with.
   *
   * A model tried the menu's block before the menu was made, was refused,
   * and after making the menu said there is no block for it (framework
   * run of 2026-11-27).
   */
  public function testANewMenuGivesItsBlock(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_menus_create_menu');
    foreach (['id' => 'help', 'label' => 'Help'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertTrue($tool->getResult()->isSuccess(), (string) $tool->getResult()->getMessage());
    $this->assertSame('system_menu_block:help', $tool->getResult()->getContextValues()['block_plugin_id'] ?? NULL);
    $this->assertStringContainsString('system_menu_block:help', (string) $tool->getResult()->getMessage());
  }

  /**
   * A link the user may not reach is not in the tree, nor its IDs.
   *
   * Core's check put a placeholder in its place, which kept the link's
   * plugin ID and entity ID (audit of 1.0.0-beta43).
   */
  public function testTheTreeLeavesOutWhatTheUserMayNotReach(): void {
    \Drupal\menu_link_content\Entity\MenuLinkContent::create(['title' => 'Settings', 'link' => ['uri' => 'internal:/admin/config'], 'menu_name' => 'main'])->save();
    $open = \Drupal\menu_link_content\Entity\MenuLinkContent::create(['title' => 'Home', 'link' => ['uri' => 'internal:/'], 'menu_name' => 'main']);
    $open->save();
    $this->setUpCurrentUser([], ['access content']);
    $tree = $this->container->get('mcp_tools.menu')->getMenuTree('main');
    $this->assertSame([(int) $open->id()], array_column($tree['tree'], 'id'), 'A link the user may not reach was in the tree: ' . json_encode($tree));
  }

  /**
   * A menu manager sees every link, as on the menu's own form.
   *
   * Links to pages the manager may not reach went missing from the tree,
   * and could not be found or moved (review of the audit fixes).
   */
  public function testAMenuManagerSeesEveryLink(): void {
    $settings = \Drupal\menu_link_content\Entity\MenuLinkContent::create(['title' => 'Settings', 'link' => ['uri' => 'internal:/admin/config'], 'menu_name' => 'main']);
    $settings->save();
    $this->setUpCurrentUser([], ['access content', 'administer menu']);
    $tree = $this->container->get('mcp_tools.menu')->getMenuTree('main');
    $this->assertContains((int) $settings->id(), array_column($tree['tree'], 'id'), 'A menu manager lost a link from the tree: ' . json_encode($tree));
    $this->assertContains('Settings', array_column($tree['tree'], 'title'));
  }

}
