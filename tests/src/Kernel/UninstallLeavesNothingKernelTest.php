<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Service\ControlledAccounts;

/**
 * Uninstalling the module takes what it stored outside config with it.
 *
 * Drupal removes a module's config, not its key-value or State entries.
 * The list of accounts a connection made (beta32) and the rate limit
 * counters stayed behind (the beta32 review's open point).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class UninstallLeavesNothingKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The list and the counters go; State of other modules stays.
   */
  public function testUninstallTakesItsDataAlong(): void {
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $installer = $this->container->get('module_installer');
    $installer->install(['mcp_tools']);
    ControlledAccounts::add(7);
    $this->container->get('state')->set('mcp_tools.rate_limit.client.write.123', 3);
    $this->container->get('state')->set('mcp_tools.read_rate_limit.client.read.123', 4);
    $this->container->get('state')->set('system.not_ours', 1);
    $this->assertTrue(ControlledAccounts::has(7));

    $installer->uninstall(['mcp_tools']);

    $this->assertSame([], $this->container->get('keyvalue')->get('mcp_tools.controlled_accounts')->getAll(), 'The list of accounts a connection made stayed.');
    $state = $this->container->get('state');
    $state->resetCache();
    $this->assertNull($state->get('mcp_tools.rate_limit.client.write.123'), 'A rate limit counter stayed.');
    $this->assertNull($state->get('mcp_tools.read_rate_limit.client.read.123'), 'A rate limit counter stayed.');
    $this->assertSame(1, $state->get('system.not_ours'), 'State of another module was removed.');
  }

}
