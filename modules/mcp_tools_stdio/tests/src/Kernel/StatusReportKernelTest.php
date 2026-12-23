<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_stdio\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_stdio\Install\Requirements\McpToolsStdioRequirements;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the STDIO server says on the status report and at install time.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_stdio')]
final class StatusReportKernelTest extends KernelTestBase {

  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_stdio'];

  /**
   * With the SDK installed, neither check has anything to say.
   */
  public function testWithTheSdkThereIsNothingToSay(): void {
    $this->assertSame([], $this->container->get('module_handler')->invoke('mcp_tools_stdio', 'runtime_requirements') ?? []);
    $this->assertSame([], McpToolsStdioRequirements::getRequirements());
  }

}
