<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_users\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\user\Entity\Role;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;

/**
 * Blocking and activating a user are write operations.
 *
 * Both tools were declared as read operations. The server then told clients
 * they change nothing, listed them to read-only sessions, and skipped the
 * config-only rule for them: with that mode on, a session could still block
 * an account.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_users')]
final class UserStatusToolsKernelTest extends KernelTestBase {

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
    'mcp_tools_users',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    // The first user is uid 1 and passes every permission check, so the
    // session runs as a second one.
    $this->createUser();
    $this->setUpCurrentUser([], ['mcp_tools use users', 'administer users']);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->save();
  }

  /**
   * Calls a tool through the handler as the server builds it.
   *
   * @return array{denied: bool, error: bool, text: string}
   *   What came back.
   */
  private function call(string $tool, array $arguments, array $scopes): array {
    $this->container->get('mcp_tools.access_manager')->setScopes($scopes);
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      FALSE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      NULL,
      NULL,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnArgument(1);

    $response = $handler->handle((new CallToolRequest($tool, $arguments))->withId(1), $session);
    $text = (string) ($response->result->content[0]->text ?? '');

    return [
      'denied' => str_contains($text, 'Access denied'),
      'error' => (bool) $response->result->isError,
      'text' => $text,
    ];
  }

  /**
   * Whether the account can log in, read from storage.
   */
  private function isActive(int $uid): bool {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$uid]);
    $user = $storage->load($uid);
    $this->assertInstanceOf(User::class, $user);
    return $user->isActive();
  }

  /**
   * Clients are not told that these tools change nothing.
   */
  public function testClientsAreToldTheToolsWrite(): void {
    $tools = $this->container->get('plugin.manager.tool');
    $converter = new ToolApiSchemaConverter();
    foreach (['mcp_block_user', 'mcp_activate_user'] as $id) {
      $annotations = $converter->toolDefinitionToAnnotations($tools->getDefinition($id));
      $this->assertFalse($annotations['readOnlyHint'], "$id is not read-only.");
    }
  }

  /**
   * A session with the read scope alone is refused before the tool runs.
   */
  public function testReadScopeIsRefused(): void {
    $uid = (int) $this->createUser()->id();

    $result = $this->call('mcp_block_user', ['uid' => $uid], ['read']);
    $this->assertTrue($result['denied'], $result['text']);
    $this->assertTrue($this->isActive($uid));
  }

  /**
   * Config-only mode stops both tools: a user account is content.
   */
  public function testConfigOnlyModeStopsBlockingAndActivating(): void {
    $uid = (int) $this->createUser()->id();
    $this->config('mcp_tools.settings')
      ->set('access.config_only_mode', TRUE)
      ->set('access.config_only_allowed_write_kinds', ['config'])
      ->save();

    $result = $this->call('mcp_block_user', ['uid' => $uid], ['read', 'write']);
    $this->assertTrue($result['denied'], $result['text']);
    $this->assertTrue($this->isActive($uid), 'The account was not blocked.');

    // Without the mode the same call blocks the account, so the refusal
    // above came from the mode.
    $this->config('mcp_tools.settings')->set('access.config_only_mode', FALSE)->save();
    $result = $this->call('mcp_block_user', ['uid' => $uid], ['read', 'write']);
    $this->assertFalse($result['error'], $result['text']);
    $this->assertFalse($this->isActive($uid), 'The account is blocked.');

    $this->config('mcp_tools.settings')->set('access.config_only_mode', TRUE)->save();
    $result = $this->call('mcp_activate_user', ['uid' => $uid], ['read', 'write']);
    $this->assertTrue($result['denied'], $result['text']);
    $this->assertFalse($this->isActive($uid), 'The account was not activated.');

    $this->config('mcp_tools.settings')->set('access.config_only_mode', FALSE)->save();
    $result = $this->call('mcp_activate_user', ['uid' => $uid], ['read', 'write']);
    $this->assertFalse($result['error'], $result['text']);
    $this->assertTrue($this->isActive($uid), 'The account is active again.');
  }

  /**
   * A password made up for a new user is not in the answer.
   *
   * The service returned it; only the tool's declared outputs kept it from
   * the client, by chance. A model's answer goes into transcripts and logs.
   */
  public function testAMadeUpPasswordIsNotGivenBack(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $result = $this->container->get('mcp_tools_users.user')->createUser('newperson', 'newperson@example.com');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertArrayNotHasKey('generated_password', $result['data']);
    $this->assertStringContainsString('is not shown', $result['data']['message']);
    $this->assertTrue(User::load($result['data']['uid'])->getPassword() !== NULL, 'No password was set.');
  }

  /**
   * An account's status and roles are for "administer users".
   *
   * Core keeps the two fields for it; the tools asked update access on the
   * account, which a user has for their own (audit of 1.0.0-beta43).
   */
  public function testStatusAndRolesNeedAdministerUsers(): void {
    Role::create(['id' => 'helper', 'label' => 'Helper'])->save();
    $me = $this->setUpCurrentUser([], ['mcp_tools use users', 'change own username']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $users = $this->container->get('mcp_tools_users.user');
    $uid = (int) $me->id();
    foreach ([
      'block' => fn() => $users->blockUser($uid),
      'activate' => fn() => $users->activateUser($uid),
      'update status' => fn() => $users->updateUser($uid, ['status' => FALSE]),
      'update roles' => fn() => $users->updateUser($uid, ['roles' => ['helper']]),
      'assign roles' => fn() => $users->assignRoles($uid, ['helper']),
    ] as $what => $call) {
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A user without \"administer users\" could $what: " . json_encode($result));
    }
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $account = User::load($uid);
    $this->assertTrue($account->isActive());
    $this->assertNotContains('helper', $account->getRoles());
  }

  /**
   * A status is yes or no: text is not taken for "yes".
   *
   * "blocked" and "false" activated the account, as PHP reads any text as
   * true. "false" and 0 are no, as in the other tools; the rest is refused.
   */
  public function testAStatusThatIsNoYesOrNoIsRefused(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $users = $this->container->get('mcp_tools_users.user');
    $uid = (int) $this->createUser()->id();
    $users->blockUser($uid);
    $refused = ['blocked', '', NULL, ['value' => TRUE]];
    foreach ($refused as $given) {
      $result = $users->updateUser($uid, ['status' => $given]);
      $this->assertFalse($result['success'], var_export($given, TRUE) . ': ' . json_encode($result));
      $this->assertFalse($this->isActive($uid), var_export($given, TRUE) . ' activated the account.');
    }
    $this->assertTrue($users->updateUser($uid, ['status' => 'true'])['success']);
    $this->assertTrue($this->isActive($uid));
    foreach (['false', 0] as $given) {
      $users->activateUser($uid);
      $result = $users->updateUser($uid, ['status' => $given]);
      $this->assertTrue($result['success'], var_export($given, TRUE) . ': ' . json_encode($result));
      $this->assertFalse($this->isActive($uid), var_export($given, TRUE) . ' did not block the account.');
    }

    $named = fn(string $name): array => $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => $name]);
    $result = $users->createUser('new0', 'new0@example.com', ['status' => 'blocked']);
    $this->assertFalse($result['success'], json_encode($result));
    $this->assertSame([], $named('new0'));
    $result = $users->createUser('new1', 'new1@example.com', ['status' => 'false']);
    $this->assertTrue($result['success'], json_encode($result));
    $made = $named('new1');
    $this->assertFalse(reset($made)->isActive(), '"false" made an active account.');

    // Through the tool, as a client calls it.
    $result = $this->call('mcp_create_user', ['username' => 'tooled', 'email' => 'tooled@example.com', 'status' => 'blocked'], ['read', 'write', 'admin']);
    $this->assertTrue($result['error'], $result['text']);
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'tooled']));
  }

}
