<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_oauth\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_oauth\OAuthBearer;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\simple_oauth\Entities\ClientEntityInterface;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Symfony\Component\HttpFoundation\Request;

/**
 * A scope gives MCP Tools' write or admin only where it gives the user something.
 *
 * The site maps OAuth scopes to MCP Tools' scopes by name. Any user may
 * ask for any scope when they authorize a client. For a scope that grants
 * a role the user does not hold, Simple OAuth gives that user nothing, and
 * the mapping still gave MCP Tools' write: other modules' tools that
 * declare no permission then ran writes for that user (local security
 * review, 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_oauth')]
final class ScopeMappingKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'file', 'image', 'options', 'serialization', 'consumers',
    'simple_oauth', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_oauth',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists(Oauth2Scope::class)) {
      $this->markTestSkipped('Needs simple_oauth in the codebase (the test sites have it).');
    }
    parent::setUp();
    foreach (['user', 'file', 'consumer', 'oauth2_token'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'simple_oauth', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_oauth']);
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $this->grantPermissions(Role::load('editor'), ['access content']);
    Oauth2Scope::create([
      'name' => 'mcp:write',
      'description' => 'Write',
      'grant_types' => ['authorization_code' => ['status' => TRUE, 'description' => 'Write'], 'client_credentials' => ['status' => TRUE, 'description' => 'Write']],
      'umbrella' => FALSE,
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => ['role' => 'editor'],
    ])->save();
    $this->config('mcp_tools_oauth.settings')->set('scopes', ['write' => ['mcp:write'], 'admin' => []])->set('clients', ['agent'])->save();
    // uid 1 first.
    $this->createUser();
  }

  /**
   * The MCP Tools scopes a token gets, for a token of this kind and user.
   *
   * @return string[]
   *   The scopes.
   */
  private function scopesOf(object $user, bool $authorizedByUser): array {
    $scope = $this->container->get('entity_type.manager')->getStorage('oauth2_scope')->loadByProperties(['name' => 'mcp:write']);
    $token = $this->container->get('entity_type.manager')->getStorage('oauth2_token')->create([
      'bundle' => 'access_token',
      'value' => 'test',
      'auth_user_id' => $authorizedByUser ? $user->id() : NULL,
      'scopes' => [['scope_id' => (string) array_key_first($scope)]],
    ]);
    $client = $this->createStub(ClientEntityInterface::class);
    $client->method('getIdentifier')->willReturn('agent');
    $account = $this->createStub(TokenAuthUserInterface::class);
    $account->method('isAuthenticated')->willReturn(TRUE);
    $account->method('id')->willReturn($user->id());
    $account->method('getClient')->willReturn($client);
    $account->method('getToken')->willReturn($token);
    $provider = $this->createStub('Drupal\\Core\\Authentication\\AuthenticationProviderInterface');
    $provider->method('authenticate')->willReturn($account);
    $bearer = new OAuthBearer($provider, $this->container->get('config.factory'), NULL, $this->container->get('simple_oauth.oauth2_scope.provider'));
    return $bearer->authenticate(Request::create('/_mcp_tools'))->scopes;
  }

  /**
   * The editor gets write; a user without the role does not.
   */
  public function testTheScopeMustGiveTheUserItsRole(): void {
    $editor = $this->createUser();
    $editor->addRole('editor');
    $editor->save();
    $plain = $this->createUser(['access content']);
    $this->assertSame(['read', 'write'], $this->scopesOf($editor, TRUE));
    $this->assertSame(['read'], $this->scopesOf($plain, TRUE), 'A scope that gives the user nothing gave MCP Tools\' write.');
    // A client credentials token gets the scope's permissions in full
    // (Simple OAuth's rule): the scope counts.
    $this->assertSame(['read', 'write'], $this->scopesOf($plain, FALSE));
  }

}
