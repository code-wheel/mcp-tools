<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ForeignToolTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\Invoker;

/**
 * The audit log has the calls that never came through MCP Tools.
 *
 * Tool API's runner tells of every call it runs (#3583131): one of an ECA
 * model, of an agent, of drush, of MCP Server's bridge. Before, the audit
 * log had only what came through our server, our Drupal AI bridge or
 * mcp_tools_policy. The events are not in a Tool API release yet: without
 * them there is nothing to hear, and this test is skipped.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ToolCallAuditKernelTest extends KernelTestBase {

  use ForeignToolTestTrait;
  use UserCreationTrait;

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
    'mcp_tools_cache',
    'foreign_tool_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!class_exists('Drupal\tool\Event\ToolCallFinishedEvent')) {
      $this->markTestSkipped('This Tool API has no call events (#3583131).');
    }
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    $this->setUpCurrentUser();
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->set('access.confirm_destructive_tools', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * Runs a tool as another module would: Tool API's runner, its own name.
   *
   * @param string $tool
   *   The tool.
   * @param array<string, mixed> $values
   *   The values.
   * @param string $invoker
   *   Who calls.
   */
  private function runAs(string $tool, array $values = [], string $invoker = 'eca'): void {
    $this->container->get('tool.runner')->run($tool, $values, [], new Invoker($invoker));
  }

  /**
   * A write another module ran through the runner leaves one line.
   */
  public function testAWriteOfAnotherInvokerLeavesALine(): void {
    $this->runAs('foreign_test_read');
    $this->assertSame([], $this->auditLines(), 'A read leaves no line.');

    $this->runAs('foreign_test_write');
    $this->assertTrue($this->wroteSinceLastLook());
    $lines = $this->auditLines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('run_write_tool on tool "foreign_test_write"', $lines[0]);
    $this->assertStringContainsString('"invoker":"eca"', $lines[0]);
    $this->assertStringContainsString('"provider":"foreign_tool_test"', $lines[0]);
  }

  /**
   * A call Tool API denies for access leaves a refusal line, a read too.
   *
   * The line has the values as the caller passed them, a secret redacted.
   */
  public function testACallToolApiDeniesLeavesARefusalLine(): void {
    $this->runAs('foreign_test_forbidden', [], 'ai_agents');
    $lines = $this->auditLines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('refused_call on tool "foreign_test_forbidden"', $lines[0]);
    $this->assertStringContainsString('"reason":"tool_access"', $lines[0]);
    $this->assertStringContainsString('"invoker":"ai_agents"', $lines[0]);

    // The needs-key tool reads, and declares a permission this user lacks.
    // Tool API asks for it before it looks at the values.
    $this->runAs('foreign_test_needs_key', ['title' => 'Hello', 'password' => 'hunter2']);
    $lines = $this->auditLines();
    $this->assertCount(2, $lines, implode("\n", $lines));
    $this->assertStringContainsString('refused_call on tool "foreign_test_needs_key"', $lines[1]);
    $this->assertStringContainsString('"title":"Hello"', $lines[1]);
    $this->assertStringNotContainsString('hunter2', $lines[1]);

    // Values a tool does not take are a mistake, not a refusal: no line.
    $this->runAs('foreign_test_write', ['no_such_input' => 1]);
    $this->assertFalse($this->wroteSinceLastLook());
    $this->assertCount(2, $this->auditLines());
  }

  /**
   * A log that cannot be written does not change the answer of a call.
   *
   * Tool API's runner logs what a subscriber throws, to the same log.
   */
  public function testABrokenLogDoesNotBreakTheCall(): void {
    $this->container->get('database')->schema()->dropTable('watchdog');
    $errorLog = (string) tempnam(sys_get_temp_dir(), 'mcpt');
    ini_set('error_log', $errorLog);

    $invocation = $this->container->get('tool.runner')->run('foreign_test_write', [], [], new Invoker('eca'));
    $this->assertTrue($invocation->hasExecuted());
    $this->assertTrue($this->wroteSinceLastLook());
    $this->assertStringContainsString('no audit line could be written', (string) file_get_contents($errorLog));
    unlink($errorLog);
  }

  /**
   * The line names the user the call ran as, not who was current after.
   */
  public function testTheLineNamesTheAccountOfTheCall(): void {
    $other = $this->createUser([], 'the_one_it_ran_as');
    $this->container->get('tool.runner')->run('foreign_test_write', [], [], new Invoker('drush'), $other);
    $lines = $this->auditLines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('by the_one_it_ran_as (uid: ' . $other->id() . ')', $lines[0]);
  }

  /**
   * A call mcp_tools_policy let in and Tool API denied: one line, a refusal.
   */
  public function testADenialOfACallThatWasLetInIsOneLine(): void {
    $policy = $this->container->get('mcp_tools.tool_policy');
    $forbidden = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_forbidden');
    $this->assertNull($policy->admit($forbidden, []));
    $this->runAs('foreign_test_forbidden', [], 'mcp_server');
    // MCP Server answers with an error, and the module records the call.
    $policy->record($forbidden, [], FALSE);
    $lines = $this->auditLines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('refused_call on tool "foreign_test_forbidden"', $lines[0]);

    // The next call of the tool that runs is recorded as before.
    $write = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_write');
    $this->assertNull($policy->admit($write, []));
    $this->runAs('foreign_test_write', [], 'mcp_server');
    $policy->record($write, [], TRUE);
    $this->assertCount(2, $this->auditLines());
  }

  /**
   * What came through MCP Tools is logged once, by the policy, as before.
   */
  public function testACallThroughThePolicyIsNotLoggedTwice(): void {
    $policy = $this->container->get('mcp_tools.tool_policy');
    $write = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_write');

    // Our server and our Drupal AI bridge: run(), under our own names.
    foreach (['mcp_tools', 'mcp_tools_ai'] as $ours) {
      $policy->run($write, [], new Invoker($ours));
    }
    $this->assertCount(2, $this->auditLines(), implode("\n", $this->auditLines()));

    // The mcp_tools_policy module: it lets the call in, MCP Server's bridge
    // runs it through the runner under its own name, and the module records
    // it afterwards.
    $this->assertNull($policy->admit($write, []));
    $this->runAs('foreign_test_write', [], 'mcp_server');
    $policy->record($write, [], TRUE);
    $lines = $this->auditLines();
    $this->assertCount(3, $lines, implode("\n", $lines));

    // A call that was let in and then given back is not waited for: the
    // next write of another invoker has its line.
    $this->assertNull($policy->admit($write, []));
    $policy->giveBack($write);
    $this->runAs('foreign_test_write');
    $lines = $this->auditLines();
    $this->assertCount(4, $lines, implode("\n", $lines));
    $this->assertStringContainsString('"invoker":"eca"', $lines[3]);

    // A tool of ours writes its own line, from inside its service. The
    // user may clear the caches on the site too: the tool asks it since
    // 1.0.0-beta43.
    $this->setUpCurrentUser([], ['mcp_tools use cache', 'administer site configuration']);
    $this->runAs('mcp_cache_clear_all');
    $lines = $this->auditLines();
    $this->assertCount(5, $lines, implode("\n", $lines));
    $this->assertStringNotContainsString('run_', $lines[4]);
  }

}
