<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Traits;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A kernel test's view of MCP Tools' console commands, as dr and Drush.
 *
 * A command is a class in a module's src/Command that core's dr finds, and
 * a class of the same name in its src/Drush/Commands that Drush finds.
 */
trait ConsoleCommandTrait {

  /**
   * A command as core's dr gets it, by name or alias.
   */
  protected function command(string $name): Command {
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
  protected function runCommand(string $name, array $input = []): array {
    $tester = new CommandTester($this->command($name));
    $code = $tester->execute($input, ['capture_stderr_separately' => TRUE]);
    return [$code, $tester->getDisplay(), $tester->getErrorOutput()];
  }

  /**
   * Each command is dr's, by name and alias, and Drush's, the same.
   *
   * @param string $namespace
   *   The module's namespace, for example Drupal\mcp_tools_remote.
   * @param array<string, array{0: string, 1: string[]}> $commands
   *   The class name and aliases of each command, by name.
   */
  protected function assertCoresAndDrushs(string $namespace, array $commands): void {
    foreach ($commands as $name => [$class, $aliases]) {
      $core = $this->command($name);
      $this->assertInstanceOf("$namespace\\Command\\$class", $core);
      $this->assertSame($name, $core->getName());
      $this->assertSame($aliases, $core->getAliases());
      $this->assertNotSame('', $core->getDescription(), $name);
      foreach ($aliases as $alias) {
        $this->assertInstanceOf("$namespace\\Command\\$class", $this->command($alias));
      }
      // Drush builds the class of src/Drush/Commands with create().
      $drushClass = "$namespace\\Drush\\Commands\\$class";
      $drush = $drushClass::create($this->container);
      $this->assertInstanceOf(get_class($core), $drush);
      $this->assertSame($name, $drush->getName());
      $this->assertSame($aliases, $drush->getAliases());
      $this->assertSame($core->getDescription(), $drush->getDescription(), $name);
      $this->assertSame($core->getHelp(), $drush->getHelp(), $name);
      $this->assertEquals($core->getDefinition(), $drush->getDefinition(), $name);
    }
  }

}
