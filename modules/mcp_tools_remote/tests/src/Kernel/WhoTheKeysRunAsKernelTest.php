<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\user\Entity\User;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_remote\Form\RemoteSettingsForm;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Who every key runs as is set only by one who may make a key.
 *
 * Making a key needs "administer permissions"; saving the settings form
 * needed "mcp_tools administer" alone, and it sets the account every key
 * runs as, uid 1 among them (audit of 1.0.0-beta43).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_remote')]
final class WhoTheKeysRunAsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote'];

  /**
   * Submits the settings form with these execution user values.
   *
   * @return string[]
   *   The form's errors.
   */
  private function submit(bool $useUid1, int $uid = 0): array {
    $state = (new FormState())->setValues([
      'enabled' => TRUE,
      // An autocomplete takes "name (id)".
      'execution_user_wrapper' => ['use_uid1' => $useUid1, 'execution_user' => $uid > 0 ? User::load($uid)->getAccountName() . " ($uid)" : ''],
      'allowed_ips' => '',
      'allowed_origins' => '',
      'server_name' => 'Test',
      'server_version' => '1.0.0',
      'pagination_limit' => 50,
      'include_all_tools' => FALSE,
      'gateway_mode' => FALSE,
    ]);
    $this->container->get('form_builder')->submitForm(RemoteSettingsForm::class, $state);
    return array_map('strval', $state->getErrors());
  }

  /**
   * "mcp_tools administer" alone does not point the keys at uid 1.
   */
  public function testAnMcpAdministratorDoesNotChooseTheKeysAccount(): void {
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'mcp_tools', 'mcp_tools_remote']);
    $this->createUser();
    $this->setUpCurrentUser([], ['mcp_tools administer']);
    $errors = $this->submit(TRUE);
    $this->assertStringContainsString('administer permissions', implode(' ', $errors), 'The keys were pointed at uid 1 without "administer permissions": ' . json_encode($errors));
    $this->assertNotSame(1, (int) $this->config('mcp_tools_remote.settings')->get('uid'));

    $this->setUpCurrentUser([], ['mcp_tools administer', 'administer permissions']);
    $this->assertSame([], $this->submit(TRUE));
    $this->assertSame(1, (int) $this->config('mcp_tools_remote.settings')->get('uid'));
  }

  /**
   * Taking uid 1's allowance away moves no key anywhere new.
   *
   * With uid 1 allowed and another account set, any save of the page by an
   * administrator of MCP Tools was refused (review of the audit fixes).
   */
  public function testASaveThatMovesNoKeyNeedsNothingMore(): void {
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'mcp_tools', 'mcp_tools_remote']);
    $this->createUser();
    $runner = $this->createUser();
    $this->config('mcp_tools_remote.settings')->set('uid', (int) $runner->id())->set('allow_uid1', TRUE)->save();
    $this->setUpCurrentUser([], ['mcp_tools administer']);
    $this->assertSame([], $this->submit(FALSE, (int) $runner->id()));
    $this->assertSame((int) $runner->id(), (int) $this->config('mcp_tools_remote.settings')->get('uid'));
  }

}
