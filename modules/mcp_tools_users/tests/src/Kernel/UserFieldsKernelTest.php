<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_users\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;

/**
 * A field of the account's own can be set; its base fields cannot.
 *
 * mcp_update_user took mail, status and roles only, and the JSON:API tools
 * always refuse users: a phone number or a bio field could not be set by
 * any tool (the framework's jobs on beta32). Name, password and the others
 * stay out of reach; mail, status and roles keep their own checks.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_users')]
final class UserFieldsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_users'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    FieldStorageConfig::create(['field_name' => 'field_phone', 'entity_type' => 'user', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_phone', 'entity_type' => 'user', 'bundle' => 'user', 'label' => 'Phone'])->save();
    // uid 1 first; the session runs as an account manager.
    $this->createUser();
    $this->setUpCurrentUser([], ['mcp_tools use users', 'administer users']);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The phone is set, by its name or without "field_"; the rest is refused.
   */
  public function testAnAccountsOwnFieldCanBeSet(): void {
    $users = $this->container->get('mcp_tools_users.user');
    $plain = $this->createUser([], 'plain');
    $uid = (int) $plain->id();
    $stored = function () use ($uid): User {
      $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
      return User::load($uid);
    };

    $result = $users->updateUser($uid, ['field_phone' => '555-0100']);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertSame('555-0100', $stored()->get('field_phone')->value);
    $this->assertContains('field_phone', $result['data']['changed_fields']);

    $this->assertTrue($users->updateUser($uid, ['phone' => '555-0199'])['success']);
    $this->assertSame('555-0199', $stored()->get('field_phone')->value);

    // Base fields stay out of reach, and the answer names what can be set.
    foreach (['name' => 'renamed', 'pass' => 'secret', 'uid' => 99, 'field_nope' => 'x'] as $field => $value) {
      $result = $users->updateUser($uid, [$field => $value, 'field_phone' => '000']);
      $this->assertFalse($result['success'], "$field was let through.");
      $this->assertStringContainsString('field_phone', $result['error']);
    }
    $this->assertSame('555-0199', $stored()->get('field_phone')->value, 'A refused call changed the account.');
    $this->assertSame('plain', $stored()->getAccountName());
  }

  /**
   * An account with more permissions than the caller keeps its own fields.
   *
   * Its mail was guarded: a new address and a password reset is that
   * account. A field of its own can be the same way in (a phone for the
   * codes of a second factor), and was set (local security review,
   * 2026-11-28).
   */
  public function testTheFieldsOfAStrongerAccountStay(): void {
    $users = $this->container->get('mcp_tools_users.user');
    $strong = $this->createUser(['administer site configuration', 'administer users'], 'strong');
    $uid = (int) $strong->id();
    $strong->set('field_phone', '555-0100')->save();
    $result = $users->updateUser($uid, ['field_phone' => '555-0666']);
    $this->assertFalse($result['success'], 'A field of an account with more permissions than the caller was set.');
    $this->assertStringContainsString('more permissions', (string) ($result['error'] ?? ''));
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertSame('555-0100', User::load($uid)->get('field_phone')->value);
  }

}
