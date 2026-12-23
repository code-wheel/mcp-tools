<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_stdio\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ConsoleCommandTrait;

/**
 * The mcp-tools:serve command: core's, and Drush's.
 *
 * MCP clients start it as drush mcp-tools:serve, with these options: the
 * names, aliases, options and defaults the Drush command had (2026-12-22).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ServeCommandKernelTest extends KernelTestBase {

  use ConsoleCommandTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_stdio'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools']);
  }

  /**
   * The command is dr's, by name and both aliases, and Drush's, the same.
   */
  public function testTheCommandIsCoresAndDrushs(): void {
    $this->assertCoresAndDrushs('Drupal\mcp_tools_stdio', [
      'mcp-tools:serve' => ['ServeCommand', ['mcp-tools-server', 'mcp-tools:server']],
    ]);
  }

  /**
   * The options, their modes and defaults, as the Drush command had them.
   */
  public function testTheOptionsStayAsTheyWere(): void {
    $definition = $this->command('mcp-tools:serve')->getDefinition();
    $this->assertSame([], $definition->getArguments());
    foreach (['server', 'scope', 'uid'] as $valued) {
      $this->assertTrue($definition->getOption($valued)->isValueOptional(), $valued);
      $this->assertNull($definition->getOption($valued)->getDefault(), $valued);
    }
    foreach (['all-tools', 'gateway', 'grow'] as $flag) {
      $this->assertFalse($definition->getOption($flag)->acceptValue(), $flag);
    }
    $this->assertSame(['server', 'scope', 'uid', 'all-tools', 'gateway', 'grow'], array_keys($definition->getOptions()));
  }

}
