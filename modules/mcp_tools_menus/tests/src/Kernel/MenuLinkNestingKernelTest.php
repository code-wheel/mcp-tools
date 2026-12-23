<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_menus\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A new link says where it landed, and how to nest the next one under it.
 *
 * A model asked to nest links left parent out, and every link landed at
 * the top level; the answer said only "added to 'main'" (the framework's
 * loop on 1.0.0-beta33: 16 of 16 nested menu failures were a call with no
 * parent). Landed from its patch on 2026-11-29.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_menus')]
final class MenuLinkNestingKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'link', 'menu_link_content', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_menus'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('menu_link_content');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $menus = $this->container->get('entity_type.manager')->getStorage('menu');
    if (!$menus->load('main')) {
      $menus->create(['id' => 'main', 'label' => 'Main'])->save();
    }
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Top level says so and names the parent to give; a child lands under it.
   */
  public function testALinkSaysWhereItLanded(): void {
    $service = $this->container->get('mcp_tools_menus.menu');

    $top = $service->addMenuLink('main', 'Products', 'internal:/');
    $this->assertTrue($top['success'], (string) ($top['error'] ?? ''));
    $parent = $top['data']['plugin_id'];
    $this->assertStringContainsString('at the top level (no parent)', $top['data']['message']);
    $this->assertStringContainsString("pass parent=$parent.", $top['data']['message'], 'The answer does not say how to nest a link under this one.');

    $child = $service->addMenuLink('main', 'Laptops', 'internal:/', ['parent' => $parent]);
    $this->assertTrue($child['success'], (string) ($child['error'] ?? ''));
    $this->assertStringContainsString("under parent $parent.", $child['data']['message']);
    $links = $this->container->get('entity_type.manager')->getStorage('menu_link_content')->loadByProperties(['title' => 'Laptops']);
    $link = reset($links);
    $this->assertInstanceOf(MenuLinkContent::class, $link);
    $this->assertSame($parent, $link->getParentId(), 'The child did not land under the parent the answer named.');

    $description = (string) $this->container->get('plugin.manager.tool')->getDefinition('mcp_menus_add_menu_link')->getInputDefinitions()['parent']->getDescription();
    $this->assertStringContainsString('plugin_id', $description);
  }

}
