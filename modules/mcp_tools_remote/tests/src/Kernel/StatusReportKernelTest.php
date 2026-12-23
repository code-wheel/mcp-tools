<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Kernel;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_remote\Install\Requirements\McpToolsRemoteRequirements;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the remote server says on the status report and at install time.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_remote')]
final class StatusReportKernelTest extends KernelTestBase {

  use UserCreationTrait;

  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote'];

  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools', 'mcp_tools_remote']);
  }

  /**
   * The status report's lines of this module.
   */
  private function report(): array {
    return $this->container->get('module_handler')->invoke('mcp_tools_remote', 'runtime_requirements') ?? [];
  }

  /**
   * Switched off: nothing about the execution user; the SDK is there.
   */
  public function testOffSaysNothing(): void {
    $this->config('mcp_tools_remote.settings')->set('enabled', FALSE)->set('uid', 0)->save();
    $this->assertSame([], $this->report());
    $this->assertSame([], McpToolsRemoteRequirements::getRequirements());
  }

  /**
   * Switched on with no execution user: an error.
   */
  public function testOnWithoutAUserIsAnError(): void {
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', 0)->save();
    $line = $this->report()['mcp_tools_remote_uid'] ?? NULL;
    $this->assertNotNull($line);
    $this->assertSame(RequirementSeverity::Error, $line['severity']);
    $this->assertSame('Not configured', (string) $line['value']);
    $this->assertArrayNotHasKey('mcp_tools_remote_sdk', $this->report());
  }

  /**
   * Switched on with a user that is gone: an error that names the uid.
   */
  public function testOnWithAMissingUserIsAnError(): void {
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', 999)->save();
    $line = $this->report()['mcp_tools_remote_uid'];
    $this->assertSame(RequirementSeverity::Error, $line['severity']);
    $this->assertSame('User not found', (string) $line['value']);
    $this->assertStringContainsString('uid 999', (string) $line['description']);
  }

  /**
   * Switched on with a user: OK, and the line names the account.
   */
  public function testOnWithAUserIsOk(): void {
    $this->createUser();
    $runner = $this->createUser([], 'mcp_runner');
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', (int) $runner->id())->save();
    $line = $this->report()['mcp_tools_remote_uid'];
    $this->assertSame(RequirementSeverity::OK, $line['severity']);
    $this->assertSame('mcp_runner (uid ' . $runner->id() . ')', (string) $line['value']);
  }

}
