<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_theme\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;

/**
 * Enabling and disabling a theme, on real services.
 *
 * Both called install() and uninstall() on the theme handler. Those moved
 * to the theme installer in Drupal 8 and are gone, so both tools failed
 * with "Call to undefined method" every time. The unit test only covered
 * the refusals.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_theme')]
final class ThemeEnableKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'dblog',
    'update',
    'tool',
    'mcp_tools',
    'mcp_tools_theme',
  ];

  /**
   * A theme can be enabled and disabled again.
   */
  public function testEnableAndDisable(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_theme.theme');

    // Drupal 10 and 11 ship Claro. Drupal 12 does not: its admin theme is
    // default_admin.
    $theme = $this->container->get('extension.list.theme')->exists('claro') ? 'claro' : 'default_admin';

    $result = $service->enableTheme($theme);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertTrue($result['data']['changed']);
    $this->assertTrue($this->container->get('theme_handler')->themeExists($theme));

    $result = $service->disableTheme($theme);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertFalse($this->container->get('theme_handler')->themeExists($theme));
  }

}
