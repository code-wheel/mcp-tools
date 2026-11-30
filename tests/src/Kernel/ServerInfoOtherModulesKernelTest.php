<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Commands\McpToolsCommands;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Drush mcp:server-info says which other modules' tools a profile offers.
 *
 * It said "Include all tools: Yes" and no more, which since the choice of
 * other modules on the settings page is not the whole answer (2026-11-29).
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools')]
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
    $commands = McpToolsCommands::create($this->container);
    $commands->setInput(new ArrayInput([]));
    $commands->setOutput($output = new BufferedOutput());
    $commands->serverInfo(['server' => NULL, 'format' => 'json', 'tools' => TRUE, 'resources' => FALSE, 'prompts' => FALSE]);
    $info = json_decode(trim($output->fetch()), TRUE);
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
