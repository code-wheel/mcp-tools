<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Commands\McpToolsCommands;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * drush mcp-tools:check-tools: the tool lint, for any module's tools.
 *
 * Strategy F1 (2026-12-08): the rules MCP Tools' own 245 tools pass, for
 * tool authors to run on theirs. tool_check_test has one fault of each.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools')]
final class CheckToolsCommandKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'tool', 'mcp_tools', 'tool_check_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['mcp_tools']);
  }

  /**
   * Runs the command; returns its exit code and what it printed.
   *
   * @return array{0: int, 1: string}
   *   The exit code and the output.
   */
  private function check(string $prefix, bool $json = FALSE): array {
    $commands = McpToolsCommands::create($this->container);
    $commands->setInput(new ArrayInput([]));
    $commands->setOutput($output = new BufferedOutput());
    $code = $commands->checkTools($prefix, ['json' => $json]);
    return [$code, $output->fetch()];
  }

  /**
   * Each fault is found, on the tool and input it is in.
   */
  public function testEachFaultIsFound(): void {
    [$code, $said] = $this->check('tool_check_test', TRUE);
    $this->assertSame(1, $code, $said);
    $result = json_decode($said, TRUE);
    $this->assertSame(3, $result['tools']);
    $found = array_map(static fn(array $f): string => "{$f['tool']} {$f['rule']} {$f['where']}", $result['findings']);
    sort($found);
    $this->assertSame([
      'tool_check_test_delete_thing deletes-undeclared tool',
      'tool_check_test_faulty bare-input input note',
      'tool_check_test_faulty names-missing-tool tool',
      'tool_check_test_faulty shapeless-list input items',
      'tool_check_test_faulty unlisted-choice input status',
    ], $found);
    $this->assertStringStartsWith('maybe', $result['findings'][array_search('tool_check_test_faulty unlisted-choice input status', array_map(static fn(array $f): string => "{$f['tool']} {$f['rule']} {$f['where']}", $result['findings']), TRUE)]['what']);
  }

  /**
   * MCP Tools' own tools here pass; no tools at all is not a pass.
   */
  public function testOwnToolsPassAndNoneIsNotAPass(): void {
    [$code, $said] = $this->check('mcp_tools');
    $this->assertSame(0, $code, $said);
    $this->assertStringContainsString('Nothing found', $said);

    [$code, $said] = $this->check('no_such_module');
    $this->assertSame(1, $code, 'A prefix with no tools passed.');
    $this->assertStringContainsString('is the module enabled', $said);
    [$code] = $this->check('no_such_module', TRUE);
    $this->assertSame(1, $code, 'A prefix with no tools passed with --json.');
  }

}
