<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The base module's commands: core's console commands, and Drush's.
 *
 * Each is a class in src/Command that core's dr finds, and a class of the
 * same name in src/Drush/Commands that Drush finds, with one definition:
 * the names, options and defaults the Drush commands had (2026-12-22).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ConsoleCommandsKernelTest extends KernelTestBase {

  /**
   * The commands: their classes and aliases.
   */
  private const COMMANDS = [
    'mcp:status' => ['StatusCommand', ['mcp-status']],
    'mcp:tools' => ['ToolsCommand', ['mcp-tools']],
    'mcp:servers' => ['ServersCommand', ['mcp-servers']],
    'mcp:server-info' => ['ServerInfoCommand', ['mcp-server']],
    'mcp:server-smoke' => ['ServerSmokeCommand', ['mcp-smoke']],
    'mcp:reset-limits' => ['ResetLimitsCommand', ['mcp-reset']],
    'mcp-tools:check-tools' => ['CheckToolsCommand', ['mcp-check-tools']],
    'mcp:dev-profile' => ['DevProfileCommand', ['mcp-dev']],
    'mcp-tools:client-config' => ['ClientConfigCommand', ['mcp-client-config']],
    'mcp-tools:setup' => ['SetupCommand', ['mcp-setup']],
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools']);
  }

  /**
   * A command as core's dr gets it, by name or alias.
   */
  private function command(string $name): Command {
    $loader = $this->container->get('console.command_loader');
    $this->assertTrue($loader->has($name), "dr has no command $name.");
    $command = $loader->get($name);
    return $command instanceof LazyCommand ? $command->getCommand() : $command;
  }

  /**
   * Runs a command as dr would.
   *
   * @return array{0: int, 1: string, 2: string}
   *   The exit code, stdout and stderr.
   */
  private function runCommand(string $name, array $input = []): array {
    $tester = new CommandTester($this->command($name));
    $code = $tester->execute($input, ['capture_stderr_separately' => TRUE]);
    return [$code, $tester->getDisplay(), $tester->getErrorOutput()];
  }

  /**
   * Each command is dr's, by name and alias, and Drush's, the same.
   */
  public function testEachCommandIsCoresAndDrushs(): void {
    foreach (self::COMMANDS as $name => [$class, $aliases]) {
      $core = $this->command($name);
      $this->assertInstanceOf("Drupal\\mcp_tools\\Command\\$class", $core);
      $this->assertSame($name, $core->getName());
      $this->assertSame($aliases, $core->getAliases());
      $this->assertNotSame('', $core->getDescription(), $name);
      foreach ($aliases as $alias) {
        $this->assertInstanceOf("Drupal\\mcp_tools\\Command\\$class", $this->command($alias));
      }
      // Drush builds the class of src/Drush/Commands with create().
      $drushClass = "Drupal\\mcp_tools\\Drush\\Commands\\$class";
      $drush = $drushClass::create($this->container);
      $this->assertInstanceOf(get_class($core), $drush);
      $this->assertSame($name, $drush->getName());
      $this->assertSame($aliases, $drush->getAliases());
      $this->assertSame($core->getDescription(), $drush->getDescription(), $name);
      $this->assertSame($core->getHelp(), $drush->getHelp(), $name);
      $this->assertEquals($core->getDefinition(), $drush->getDefinition(), $name);
    }
  }

  /**
   * The options, their modes and defaults, as the Drush commands had them.
   */
  public function testTheOptionsStayAsTheyWere(): void {
    $info = $this->command('mcp:server-info')->getDefinition();
    $this->assertNull($info->getOption('server')->getDefault());
    $this->assertTrue($info->getOption('server')->isValueOptional());
    $this->assertSame('table', $info->getOption('format')->getDefault());
    $this->assertFalse($info->getOption('tools')->acceptValue());
    $check = $this->command('mcp-tools:check-tools')->getDefinition();
    $this->assertTrue($check->getArgument('prefix')->isRequired());
    $this->assertFalse($check->getOption('json')->acceptValue());
    $client = $this->command('mcp-tools:client-config')->getDefinition();
    $this->assertSame('read,write', $client->getOption('scope')->getDefault());
    $this->assertSame('1', $client->getOption('uid')->getDefault());
    $setup = $this->command('mcp-tools:setup')->getDefinition();
    $this->assertSame('site-building', $setup->getOption('bundle')->getDefault());
    foreach (['no-limits', 'http', 'print'] as $flag) {
      $this->assertFalse($setup->getOption($flag)->acceptValue(), $flag);
    }
  }

  /**
   * Status, tools and servers print what they did.
   */
  public function testTheListings(): void {
    [$code, $out] = $this->runCommand('mcp:status');
    $this->assertSame(0, $code);
    foreach (['MCP Tools Status', 'Access Control', 'Rate Limiting', 'Enabled Submodules', 'Security Recommendations'] as $section) {
      $this->assertStringContainsString($section, $out);
    }

    [$code, $out] = $this->runCommand('mcp-tools', ['--format' => 'json']);
    $this->assertSame(0, $code);
    $tools = json_decode(trim($out), TRUE);
    $this->assertIsArray($tools);
    $this->assertNotEmpty($tools, 'The base module has tools of its own.');
    foreach ($tools as $tool) {
      $this->assertStringStartsWith('mcp_tools', $tool['provider']);
      $this->assertNotEmpty($tool['id']);
    }
    [$code, $out] = $this->runCommand('mcp:tools');
    $this->assertSame(0, $code);
    $this->assertStringContainsString('Total: ' . count($tools) . ' tools', $out);

    [$code, $out] = $this->runCommand('mcp:servers', ['--format' => 'json']);
    $this->assertSame(0, $code);
    $servers = json_decode(trim($out), TRUE);
    $this->assertArrayHasKey($servers['default_server'], $servers['servers']);
    [$code, $out] = $this->runCommand('mcp-servers');
    $this->assertSame(0, $code);
    $this->assertStringContainsString('MCP Server Profiles', $out);
  }

  /**
   * Smoke and reset: success on stderr, as Drush printed it.
   */
  public function testSmokeAndReset(): void {
    [$code, $out, $err] = $this->runCommand('mcp:server-smoke', ['--server' => 'default']);
    $this->assertSame(0, $code);
    $this->assertStringContainsString('Smoke test', $out . $err);

    // An unknown profile is an error message, with exit code 0 as before.
    [$code, $out] = $this->runCommand('mcp-smoke', ['--server' => 'no_such_profile']);
    $this->assertSame(0, $code);
    $this->assertStringContainsString('Unknown MCP server profile: no_such_profile.', $out);

    [$code, $out, $err] = $this->runCommand('mcp:reset-limits');
    $this->assertSame(0, $code);
    $this->assertSame('', trim($out));
    $this->assertStringContainsString('[OK] Rate limits reset for current client.', $err);
  }

  /**
   * The development preset, without the submodules.
   */
  public function testDevProfile(): void {
    [$code, $out, $err] = $this->runCommand('mcp:dev-profile', ['--skip-modules' => TRUE]);
    $this->assertSame(0, $code);
    $this->assertStringContainsString('Skipped module installation (--skip-modules).', $out);
    $this->assertStringContainsString('Applied development mode preset.', $err);
    $settings = $this->config('mcp_tools.settings');
    $this->assertSame('development', $settings->get('mode'));
    $this->assertFalse($settings->get('rate_limiting.enabled'));
  }

  /**
   * The client config: JSON alone on stdout.
   */
  public function testClientConfig(): void {
    [$code, $out, $err] = $this->runCommand('mcp-tools:client-config', ['--scope' => 'read', '--uid' => '2']);
    $this->assertSame(0, $code);
    $this->assertStringContainsString('Save this as one of:', $err);
    $config = json_decode($out, TRUE);
    $this->assertIsArray($config, 'stdout is the JSON alone.');
    $args = $config['mcpServers']['drupal']['args'];
    $this->assertContains('mcp-tools:serve', $args);
    $this->assertContains('--scope=read', $args);
    $this->assertContains('--uid=2', $args);
  }

}
