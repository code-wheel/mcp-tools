<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\user\Entity\Role;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;

/**
 * A permission whose description is a render array reads as its text.
 *
 * Core's filter module describes each "use text format" permission with a
 * render array (#prefix, #markup, #suffix). The list cast it to a string:
 * "Array" in the answer and a PHP warning, on any site with text formats
 * (seen 2026-11-27 on a site built from the standard recipe; the sweep's
 * sites have none).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class PermissionTextKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure'];

  /**
   * The description of a text format's permission is its words.
   */
  public function testARenderArrayDescriptionIsItsText(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'filter', 'mcp_tools']);
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    $permission = $this->container->get('user.permissions')->getPermissions()['use text format full_html'] ?? [];
    $this->assertIsArray($permission['description'] ?? NULL, 'Core describes it with a render array no more; this test is moot.');

    $result = $this->container->get('mcp_tools.user_analysis')->getPermissions('full_html');
    $found = NULL;
    foreach ($result['data']['by_provider'] ?? $result['by_provider'] ?? [] as $group) {
      foreach ($group['permissions'] ?? $group as $item) {
        if (($item['name'] ?? '') === 'use text format full_html') {
          $found = $item;
        }
      }
    }
    $this->assertNotNull($found, json_encode($result));
    $this->assertStringNotContainsString('Array', (string) ($found['description'] ?? ''));
    $this->assertStringContainsString('security', strtolower((string) ($found['description'] ?? '')), json_encode($found));
  }

  /**
   * A role's permissions read the same way.
   */
  public function testARolesPermissionReadsAsItsText(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'filter', 'mcp_tools']);
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    Role::create(['id' => 'writer', 'label' => 'Writer'])->grantPermission('use text format full_html')->save();

    $result = $this->container->get('mcp_tools_structure.role')->getRolePermissions('writer');
    $found = NULL;
    foreach ($result['data']['permissions_by_provider'] ?? [] as $items) {
      foreach ($items as $item) {
        if (($item['id'] ?? '') === 'use text format full_html') {
          $found = $item;
        }
      }
    }
    $this->assertNotNull($found, json_encode($result));
    $this->assertStringNotContainsString('Array', $found['description']);
    $this->assertStringContainsString('security', strtolower($found['description']), json_encode($found));
  }

}
