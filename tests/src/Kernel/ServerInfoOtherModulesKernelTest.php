<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Command\ServerInfoCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Drush mcp:server-info says which other modules' tools a profile offers.
 *
 * It said "Include all tools: Yes" and no more, which since the choice of
 * other modules on the settings page is not the whole answer (2026-11-29).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ServerInfoOtherModulesKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'foreign_tool_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools']);
  }

  /**
   * The JSON of drush mcp:server-info --format=json --tools.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  private function info(): array {
    $tester = new CommandTester($this->container->get(ServerInfoCommand::class));
    $tester->execute(['--format' => 'json', '--tools' => TRUE]);
    $info = json_decode(trim($tester->getDisplay()), TRUE);
    $this->assertIsArray($info, 'drush mcp:server-info gave no JSON.');
    return $info;
  }

  /**
   * Off, every module while none was chosen, the ticked ones, none.
   */
  public function testTheOtherModulesOfAProfile(): void {
    $info = $this->info();
    $this->assertFalse($info['include_all_tools']);
    $this->assertSame([], $info['other_modules'] ?? 'missing', 'server-info does not say which other modules are offered.');
    $this->assertNotContains('foreign_test_read', $info['tools']);

    $this->config('mcp_tools.servers')->set('servers.default.include_all_tools', TRUE)->save();
    $info = $this->info();
    $this->assertSame('all', $info['other_modules']);
    $this->assertContains('foreign_test_read', $info['tools']);

    $this->config('mcp_tools.settings')->set('access.other_modules', ['foreign_tool_test'])->save();
    $info = $this->info();
    $this->assertSame(['foreign_tool_test'], $info['other_modules']);
    $this->assertContains('foreign_test_read', $info['tools']);

    $this->config('mcp_tools.settings')->set('access.other_modules', [])->save();
    $info = $this->info();
    $this->assertSame([], $info['other_modules']);
    $this->assertNotContains('foreign_test_read', $info['tools'], 'server-info lists a tool of a module the site did not tick.');
    $this->assertContains('mcp_tools_get_site_status', $info['tools']);
  }

}
