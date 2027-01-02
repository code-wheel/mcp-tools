<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_remote\Command\RemoteSetupCommand;
use Drupal\Tests\mcp_tools\Traits\ConsoleCommandTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The remote key and setup commands: core's console commands, and Drush's.
 *
 * The names, aliases, arguments, options, defaults and output the Drush
 * commands had (2026-12-22).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class RemoteCommandsKernelTest extends KernelTestBase {

  use ConsoleCommandTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools', 'mcp_tools_remote']);
  }

  /**
   * Each command is dr's, by name and alias, and Drush's, the same.
   */
  public function testEachCommandIsCoresAndDrushs(): void {
    $this->assertCoresAndDrushs('Drupal\mcp_tools_remote', [
      'mcp-tools:remote-key-create' => ['RemoteKeyCreateCommand', ['mcp-tools-remote:key-create']],
      'mcp-tools:remote-key-list' => ['RemoteKeyListCommand', ['mcp-tools-remote:key-list']],
      'mcp-tools:remote-key-revoke' => ['RemoteKeyRevokeCommand', ['mcp-tools-remote:key-revoke']],
      'mcp-tools:remote-setup' => ['RemoteSetupCommand', ['mcp-tools-remote:setup']],
    ]);
  }

  /**
   * The arguments and options, their modes and defaults, as they were.
   */
  public function testTheOptionsStayAsTheyWere(): void {
    $create = $this->command('mcp-tools:remote-key-create')->getDefinition();
    $defaults = array_map(static fn($o) => $o->getDefault(), $create->getOptions());
    $this->assertSame(['label' => '', 'scopes' => 'read', 'ttl' => 0], $defaults);
    foreach ($create->getOptions() as $name => $option) {
      $this->assertTrue($option->isValueOptional(), $name);
    }
    $list = $this->command('mcp-tools:remote-key-list')->getDefinition();
    $this->assertSame('table', $list->getOption('format')->getDefault());
    $this->assertTrue($list->getOption('format')->isValueOptional());
    $revoke = $this->command('mcp-tools:remote-key-revoke')->getDefinition();
    $this->assertSame(['keyId'], array_keys($revoke->getArguments()));
    $this->assertTrue($revoke->getArgument('keyId')->isRequired());
    $setup = $this->command('mcp-tools:remote-setup')->getDefinition();
    $this->assertSame('mcp_tools_remote', $setup->getOption('username')->getDefault());
    $this->assertSame('mcp_tools_remote_executor', $setup->getOption('role')->getDefault());
    $this->assertSame('site_health,content,config,structure,views,blocks,menus,users,media', $setup->getOption('categories')->getDefault());
    $this->assertFalse($setup->getOption('allow-uid1')->acceptValue());
  }

  /**
   * A key is made, listed, revoked; revoked again, it is not found.
   */
  public function testKeys(): void {
    [$code, $out] = $this->runCommand('mcp-tools:remote-key-create', [
      '--label' => 'My Key',
      '--scopes' => 'read,write',
      '--ttl' => '3600',
    ]);
    $this->assertSame(0, $code);
    $this->assertMatchesRegularExpression('/^Key ID: (\S+)\nAPI Key: \S+\n\nStore this API key now; it cannot be shown again.\n$/', $out);
    preg_match('/^Key ID: (\S+)/', $out, $m);
    $keyId = $m[1];

    [$code, $out] = $this->runCommand('mcp-tools-remote:key-list', ['--format' => 'json']);
    $this->assertSame(0, $code);
    $keys = json_decode($out, TRUE);
    $this->assertSame('My Key', $keys[$keyId]['label']);
    $this->assertSame(['read', 'write'], $keys[$keyId]['scopes']);
    [$code, $out] = $this->runCommand('mcp-tools:remote-key-list');
    $this->assertSame(0, $code);
    $this->assertStringContainsString('Last used', $out);
    $this->assertMatchesRegularExpression("/^ +$keyId +My Key +read,write +[0-9]+ +$/m", $out);

    [$code, $out, $err] = $this->runCommand('mcp-tools:remote-key-revoke', ['keyId' => $keyId]);
    $this->assertSame(0, $code);
    $this->assertSame('', trim($out));
    $this->assertStringContainsString("[OK] Revoked key: $keyId", $err);
    // Not found: a warning, marked as Drush marked it, and exit 0.
    [$code, $out] = $this->runCommand('mcp-tools-remote:key-revoke', ['keyId' => $keyId]);
    $this->assertSame(0, $code);
    $this->assertStringContainsString(" ! [WARNING] Key not found: $keyId", $out);
    $this->assertSame([], $this->container->get('mcp_tools_remote.api_key_manager')->listKeys());
  }

  /**
   * Setup makes the role and the user, and refuses uid 1 unless asked.
   */
  public function testSetup(): void {
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    [$code, $out] = $this->runCommand('mcp-tools:remote-setup', ['--username' => 'admin']);
    $this->assertSame(0, $code);
    // The error block wraps the line; read it as one.
    $this->assertStringContainsString('[ERROR] Refusing to use uid 1 for remote execution. Re-run with --allow-uid1 to override.', preg_replace('/\s+/', ' ', $out));
    $this->assertNull(Role::load('mcp_tools_remote_executor'), 'It granted something before refusing.');

    [$code, $out, $err] = $this->runCommand('mcp-tools-remote:setup', ['--categories' => 'site_health,users']);
    $this->assertSame(0, $code);
    $this->assertStringContainsString('[OK] Remote execution user configured.', $err);
    $users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => 'mcp_tools_remote']);
    $user = reset($users);
    $this->assertNotFalse($user);
    $this->assertStringContainsString('Execution user: mcp_tools_remote (uid: ' . $user->id() . ')', $out);
    $this->assertStringContainsString('Granted categories: site_health, users', $out);
    $this->assertStringContainsString('administer users', $out, 'The users category says what it leaves to a person.');
    // The permissions of Drupal the reads need are named, and not granted.
    $said = preg_replace('/[\s!]+/', ' ', $out);
    $this->assertStringContainsString('"access site reports": mcp_tools_analyze_watchdog', $said);
    $this->assertStringContainsString('"administer permissions": mcp_tools_get_permissions, mcp_tools_get_roles', $said);
    $this->assertStringNotContainsString('mcp_tools_get_config', $said, 'A category that was not chosen.');
    $this->assertFalse(Role::load('mcp_tools_remote_executor')->hasPermission('access site reports'));
    $this->assertTrue($user->hasRole('mcp_tools_remote_executor'));
    $role = Role::load('mcp_tools_remote_executor');
    $this->assertTrue($role->hasPermission('mcp_tools use users'));
    $this->assertTrue($role->hasPermission('mcp_tools use discovery'));
    $this->assertSame((int) $user->id(), $this->config('mcp_tools_remote.settings')->get('uid'));
  }

  /**
   * The tools are named in one order, whatever order the disk gives them in.
   */
  public function testSetupNamesTheToolsInOrder(): void {
    // Uid 1 is taken, or the account setup makes would be it.
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    $tools = $this->container->get('plugin.manager.tool')->getDefinitions();
    $said = [];
    foreach (['ksort', 'krsort'] as $order) {
      $order($tools);
      $manager = $this->createStub(PluginManagerInterface::class);
      $manager->method('getDefinitions')->willReturn($tools);
      $command = new RemoteSetupCommand($this->container->get('entity_type.manager'), $this->container->get('config.factory'), $this->container->get('user.permissions'), $manager);
      $tester = new CommandTester($command);
      $this->assertSame(0, $tester->execute(['--categories' => 'site_health,users'], ['capture_stderr_separately' => TRUE]));
      $said[] = $tester->getDisplay();
    }
    $this->assertStringContainsString('"administer permissions": mcp_tools_get_permissions, mcp_tools_get_roles', preg_replace('/[\s!]+/', ' ', $said[0]));
    $this->assertSame($said[0], $said[1]);
  }

  /**
   * A scope that is none is said, and no key is made.
   */
  public function testAScopeThatIsNone(): void {
    [$code, $out] = $this->runCommand('mcp-tools:remote-key-create', ['--scopes' => 'read,wrtie']);
    $this->assertSame([], $this->container->get('mcp_tools_remote.api_key_manager')->listKeys(), $out);
    $this->assertSame(1, $code);
    $this->assertStringContainsString('wrtie', $out);
  }

  /**
   * A --ttl that is no whole number of seconds is said, and no key is made.
   *
   * "never" and "abc" made a key that never expires, "30d" one of 30 seconds.
   */
  public function testATtlThatIsNoNumberOfSeconds(): void {
    $manager = $this->container->get('mcp_tools_remote.api_key_manager');
    foreach (['never', 'abc', '30d', '1.5', '-60', '1e3'] as $ttl) {
      [$code, $out] = $this->runCommand('mcp-tools:remote-key-create', ['--ttl' => $ttl]);
      $this->assertSame([], $manager->listKeys(), "--ttl=$ttl made a key.");
      $this->assertSame(1, $code, $ttl);
      $this->assertStringContainsString('seconds', $out);
    }
    foreach (['0', NULL] as $ttl) {
      [$code] = $this->runCommand('mcp-tools:remote-key-create', ['--ttl' => $ttl]);
      $this->assertSame(0, $code);
    }
    $this->assertSame([NULL, NULL], array_values(array_column($manager->listKeys(), 'expires')));
  }

}
