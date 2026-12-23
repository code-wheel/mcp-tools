<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_mcp_server\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ConsoleCommandTrait;

/**
 * The mcp-tools:mcp-server-sync command: core's, and Drush's.
 *
 * Without MCP Server 1.x (whose tool configs it makes), as on every site
 * the tests run on: core builds the command with the site's container, so
 * the container must build, and the command says it cannot sync.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class McpServerSyncCommandKernelTest extends KernelTestBase {

  use ConsoleCommandTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'tool', 'mcp_tools', 'mcp_tools_mcp_server'];

  /**
   * The command is dr's, by name and alias, and Drush's, the same.
   */
  public function testTheCommandIsCoresAndDrushs(): void {
    $this->assertCoresAndDrushs('Drupal\mcp_tools_mcp_server', [
      'mcp-tools:mcp-server-sync' => ['McpServerSyncCommand', ['mcp-tools:mcp-server:sync']],
    ]);
  }

  /**
   * The options, their modes and defaults, as the Drush command had them.
   */
  public function testTheOptionsStayAsTheyWere(): void {
    $definition = $this->command('mcp-tools:mcp-server-sync')->getDefinition();
    $this->assertSame(['enable', 'enable-read', 'auth-mode', 'update-existing', 'dry-run'], array_keys($definition->getOptions()));
    foreach (['enable', 'enable-read', 'update-existing', 'dry-run'] as $flag) {
      $this->assertFalse($definition->getOption($flag)->acceptValue(), $flag);
    }
    $this->assertTrue($definition->getOption('auth-mode')->isValueOptional());
    $this->assertSame('required', $definition->getOption('auth-mode')->getDefault());
  }

  /**
   * Without MCP Server's tool manager: an error, exit 0 as before.
   */
  public function testWithoutMcpServerItCannotSync(): void {
    [$code, $out] = $this->runCommand('mcp-tools:mcp-server:sync', ['--dry-run' => TRUE]);
    $this->assertSame(0, $code);
    $this->assertStringContainsString('mcp_server tool plugin "tool_api" not found; cannot sync.', $out);
  }

}
