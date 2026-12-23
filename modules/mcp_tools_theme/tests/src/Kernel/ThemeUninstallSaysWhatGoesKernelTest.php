<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_theme\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\block\Entity\Block;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;

/**
 * Uninstalling a theme says which blocks go with it.
 *
 * The blocks placed in a theme are deleted when the theme is uninstalled:
 * the whole layout a person made for it. The tool said "uninstalled
 * successfully" and no more.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_theme')]
final class ThemeUninstallSaysWhatGoesKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'block', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_theme'];

  /**
   * The placed blocks of the theme are named, before and after.
   */
  public function testThePlacedBlocksAreNamed(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    // Not the default theme, which is not uninstalled. Drupal 11 ships
    // Claro, Drupal 12 default_admin in its place.
    $theme = $this->container->get('extension.list.theme')->exists('claro') ? 'claro' : 'default_admin';
    $this->container->get('theme_installer')->install([$theme]);
    // A new container after the install: the scopes are set on this one.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    Block::create(['id' => 'stark_powered', 'theme' => $theme, 'region' => 'content', 'plugin' => 'system_powered_by_block'])->save();

    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_theme_disable');
    $this->assertStringContainsString('block.block.stark_powered', (string) $tool->reasonToAsk(['theme' => $theme]), 'The question before the uninstall of a theme does not name its placed blocks.');
    $this->assertNull($tool->reasonToAsk(['theme' => 'no_such_theme']));
    // The default theme is not uninstalled: nobody is asked about it.
    $this->assertNull($tool->reasonToAsk(['theme' => $this->config('system.theme')->get('default')]));

    $result = $this->container->get('mcp_tools_theme.theme')->disableTheme($theme);
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertNull(Block::load('stark_powered'), 'Drupal no longer deletes a theme\'s blocks with the theme: this test no longer shows what it is for.');
    // The theme's own blocks, placed when it was installed, are among them.
    $this->assertContains('block.block.stark_powered', $result['data']['also_deleted'] ?? [], 'A placed block went with the theme, and the answer does not say so: ' . json_encode($result));
    foreach ($result['data']['also_deleted'] as $name) {
      $this->assertNull($this->container->get('config.factory')->get($name)->get('id'), "$name is said to be deleted and is there.");
    }
    $this->assertStringContainsString('deleted with it', $result['data']['message']);
  }

}
