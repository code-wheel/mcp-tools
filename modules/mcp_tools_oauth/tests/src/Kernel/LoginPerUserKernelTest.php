<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_oauth\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\consumers\Entity\Consumer;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Symfony\Component\HttpFoundation\Request;

/**
 * A Simple OAuth token logs a client in as its own Drupal user.
 *
 * Plan D. The HTTP endpoint ran every call as one configured account; MCP
 * Server's one clear lead over us was a token per user. With this module a
 * token's call runs as its user, with that user's permissions as the
 * token's scopes let it have them, and our write scope only through a
 * scope the site mapped.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_oauth')]
final class LoginPerUserKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'image', 'options', 'serialization', 'path_alias',
    'consumers', 'simple_oauth', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_content', 'mcp_tools_oauth',
  ];

  /**
   * The account the token acts as.
   */
  private object $editor;

  /**
   * The account API keys run as.
   */
  private object $runner;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // CI builds a site without Simple OAuth, and a kernel test cannot boot
    // with a module that is not there: skip before the boot. The test
    // sites of the harness have it, so it runs there.
    if (!class_exists(Oauth2Scope::class)) {
      $this->markTestSkipped('Needs simple_oauth in the codebase (the test sites have it).');
    }
    parent::setUp();
    foreach (['user', 'node', 'file', 'consumer', 'oauth2_token', 'path_alias'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'user', 'simple_oauth', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_oauth']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // Simple OAuth signs its tokens with a key pair of the site's.
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $private);
    $public = openssl_pkey_get_details($key)['key'];
    mkdir($this->siteDirectory . '/keys', 0775);
    foreach (['private' => $private, 'public' => $public] as $name => $pem) {
      file_put_contents("{$this->siteDirectory}/keys/$name.key", $pem);
      chmod("{$this->siteDirectory}/keys/$name.key", 0660);
    }
    $this->config('simple_oauth.settings')
      ->set('public_key', "{$this->siteDirectory}/keys/public.key")
      ->set('private_key', "{$this->siteDirectory}/keys/private.key")
      ->save();

    // uid 1 first, then the two accounts.
    $this->createUser();
    $this->runner = $this->createUser();
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $this->grantPermissions(Role::load('editor'), ['access content', 'create page content', 'mcp_tools use content']);
    $this->editor = $this->createUser();
    $this->editor->addRole('editor');
    $this->editor->save();
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', (int) $this->runner->id())->save();
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();

    // Two scopes that give the editor role; only one is mapped to our write.
    $scopes = [];
    foreach (['mcp:write', 'mcp:read'] as $name) {
      $scope = Oauth2Scope::create([
        'name' => $name,
        'description' => $name,
        'grant_types' => ['client_credentials' => ['status' => TRUE, 'description' => $name]],
        'umbrella' => FALSE,
        'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
        'granularity_configuration' => ['role' => 'editor'],
      ]);
      $scope->save();
      $scopes[] = $scope->id();
    }
    // Two clients with the same scopes: the agent, and another app of the
    // site that is not meant to call MCP Tools.
    foreach (['agent' => 'Agent', 'other_app' => 'Other app'] as $clientId => $label) {
      Consumer::create([
        'client_id' => $clientId,
        'label' => $label,
        'grant_types' => ['client_credentials'],
        'scopes' => $scopes,
        'secret' => "$clientId-secret",
        'user_id' => $this->editor->id(),
      ])->save();
    }
    $this->config('mcp_tools_oauth.settings')->set('scopes', ['write' => ['mcp:write'], 'admin' => []])->set('clients', ['agent'])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * A token from Simple OAuth's own endpoint, for the given scope.
   */
  private function token(string $scope, string $client = 'agent'): string {
    $response = $this->container->get('http_kernel')->handle(Request::create('/oauth/token', 'POST', [
      'grant_type' => 'client_credentials',
      'client_id' => $client,
      'client_secret' => "$client-secret",
      'scope' => $scope,
    ]));
    $body = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return (string) $body['access_token'];
  }

  /**
   * One JSON-RPC message to the endpoint; returns the response.
   */
  private function post(string $bearer, array $message, string $session = ''): object {
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], json_encode($message));
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set('Authorization', 'Bearer ' . $bearer);
    if ($session !== '') {
      $request->headers->set('Mcp-Session-Id', $session);
    }
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The login documents hide with the endpoint.
   *
   * The endpoint answers 404 while it is off, and to an address outside its
   * list, so that it stays hidden. The two documents that describe it
   * answered anyone, with its address, its name and the scope names (local
   * security review, 2026-11-28).
   */
  public function testTheLoginDocumentsHideWithTheEndpoint(): void {
    $kernel = $this->container->get('http_kernel');
    $paths = ['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/_mcp_tools', '/.well-known/oauth-authorization-server'];
    foreach ($paths as $path) {
      $this->assertSame(200, $kernel->handle(Request::create($path))->getStatusCode(), "$path is not there while the endpoint is on.");
    }
    $this->config('mcp_tools_remote.settings')->set('allowed_ips', ['10.9.8.7'])->save();
    foreach ($paths as $path) {
      $this->assertSame(404, $kernel->handle(Request::create($path))->getStatusCode(), "$path answers an address outside the endpoint's list.");
    }
    $this->config('mcp_tools_remote.settings')->set('allowed_ips', [])->set('enabled', FALSE)->save();
    foreach ($paths as $path) {
      $this->assertSame(404, $kernel->handle(Request::create($path))->getStatusCode(), "$path answers while the endpoint is off.");
    }
  }

  /**
   * A token whose user is uid 1 runs nothing, unless the site allows uid 1.
   *
   * The endpoint refuses to run an API key's calls as uid 1 unless the site
   * turned allow_uid1 on. A token's user was taken as it was: a token of
   * uid 1 ran as uid 1, and Simple OAuth keeps uid 1's all-access pass for
   * a token uid 1 authorized (local security review, 2026-11-28).
   */
  public function testATokenOfUid1IsRefused(): void {
    $scope = $this->container->get('entity_type.manager')->getStorage('oauth2_scope')->loadByProperties(['name' => 'mcp:read']);
    Consumer::create([
      'client_id' => 'admin_agent',
      'label' => 'Admin agent',
      'grant_types' => ['client_credentials'],
      'scopes' => array_keys($scope),
      'secret' => 'admin_agent-secret',
      'user_id' => 1,
    ])->save();
    $this->config('mcp_tools_oauth.settings')->set('clients', ['agent', 'admin_agent'])->save();
    $token = $this->token('mcp:read', 'admin_agent');
    $message = [
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ];
    $refused = $this->post($token, $message);
    $this->assertSame(403, $refused->getStatusCode(), 'A token of uid 1 ran with allow_uid1 off: ' . substr((string) $refused->getContent(), 0, 200));
    $this->assertStringContainsString('uid 1', (string) $refused->getContent());

    $this->config('mcp_tools_remote.settings')->set('allow_uid1', TRUE)->save();
    $this->assertSame(200, $this->post($token, $message)->getStatusCode(), 'A token of uid 1 was refused with allow_uid1 on.');
  }

  /**
   * Opens a session with a token and makes a page through the content tool.
   */
  private function makePage(string $bearer, string $title): void {
    $init = $this->post($bearer, [
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]);
    $this->assertSame(200, $init->getStatusCode(), substr((string) $init->getContent(), 0, 300));
    $session = (string) $init->headers->get('Mcp-Session-Id');
    $this->post($bearer, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session);
    $this->post($bearer, [
      'jsonrpc' => '2.0',
      'id' => 2,
      'method' => 'tools/call',
      'params' => ['name' => 'mcp_create_content', 'arguments' => ['type' => 'page', 'title' => $title]],
    ], $session);
  }

  /**
   * The owner of the page of that title, or NULL when there is none.
   */
  private function ownerOf(string $title): ?int {
    $ids = $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('title', $title)->execute();
    return $ids === [] ? NULL : (int) $this->container->get('entity_type.manager')->getStorage('node')->load(reset($ids))->getOwnerId();
  }

  /**
   * The token's user makes the page; a token without write cannot.
   */
  public function testATokenRunsAsItsOwnUser(): void {
    $this->makePage($this->token('mcp:write'), 'From the agent');
    $this->assertSame((int) $this->editor->id(), $this->ownerOf('From the agent'), 'The call did not run as the token\'s user.');

    // The editor role, but no scope the site mapped to our write: read only.
    $this->makePage($this->token('mcp:read'), 'Not allowed');
    $this->assertNull($this->ownerOf('Not allowed'), 'A token without a mapped write scope wrote.');
  }

  /**
   * A token works here only for a client the site named.
   *
   * Simple OAuth does not bind a token to the server it is for (RFC 8707):
   * a token another app of the site got, for its own use, worked on the
   * endpoint too. With no client named, none does.
   */
  public function testATokenOfAnotherClientIsRefused(): void {
    $initialize = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]];
    $other = $this->post($this->token('mcp:write', 'other_app'), $initialize);
    $this->assertSame(401, $other->getStatusCode(), 'A token of a client the site did not name was taken: ' . substr((string) $other->getContent(), 0, 200));

    $this->config('mcp_tools_oauth.settings')->set('clients', [])->save();
    $none = $this->post($this->token('mcp:write'), $initialize);
    $this->assertSame(401, $none->getStatusCode(), 'A token was taken while the site named no client.');
  }

  /**
   * A session answers only the login that opened it.
   *
   * A session is found by its id. Each login keeps its sessions apart, so
   * the id of another user's session is no way into it, and no token is
   * no way in at all.
   */
  public function testASessionAnswersOnlyItsLogin(): void {
    $writer = $this->createUser();
    $writer->addRole('editor');
    $writer->save();
    Consumer::create([
      'client_id' => 'agent2',
      'label' => 'Agent 2',
      'grant_types' => ['client_credentials'],
      'scopes' => array_keys(Oauth2Scope::loadMultiple()),
      'secret' => 'agent2-secret',
      'user_id' => $writer->id(),
    ])->save();
    $this->config('mcp_tools_oauth.settings')->set('clients', ['agent', 'agent2'])->save();

    $mine = $this->token('mcp:write');
    $init = $this->post($mine, [
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]);
    $session = (string) $init->headers->get('Mcp-Session-Id');
    $this->assertNotSame('', $session);
    $this->post($mine, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $session);
    $call = static fn(string $title): array => [
      'jsonrpc' => '2.0',
      'id' => 2,
      'method' => 'tools/call',
      'params' => ['name' => 'mcp_create_content', 'arguments' => ['type' => 'page', 'title' => $title]],
    ];

    $theirs = $this->post($this->token('mcp:write', 'agent2'), $call('By another login'), $session);
    $this->assertNull($this->ownerOf('By another login'), 'Another user\'s token was answered in this session: ' . substr((string) $theirs->getContent(), 0, 200));
    $none = $this->post('', $call('With no token'), $session);
    $this->assertSame(401, $none->getStatusCode());
    $this->assertNull($this->ownerOf('With no token'));

    // The session still answers its own login.
    $this->post($mine, $call('By its own login'), $session);
    $this->assertSame((int) $this->editor->id(), $this->ownerOf('By its own login'));
  }

  /**
   * A token we refuse is called invalid; no token at all is not.
   *
   * RFC 6750 §3.1: a refused token gets error="invalid_token", the signal a
   * client takes to refresh or log in again. Found with Claude.ai
   * (2026-12-08): after every token was revoked it sent its old one, got a
   * 401 without the error and waited for a person to press Connect. A
   * request with no token gets no error code (the same section).
   */
  public function testARefusedTokenIsCalledInvalid(): void {
    $initialize = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]];
    $token = $this->token('mcp:write');
    $taken = $this->post($token, $initialize);
    $this->assertSame(200, $taken->getStatusCode(), substr((string) $taken->getContent(), 0, 300));

    $storage = $this->container->get('entity_type.manager')->getStorage('oauth2_token');
    foreach ($storage->loadMultiple() as $entity) {
      $entity->revoke();
      $entity->save();
    }
    foreach (['a revoked token' => $token, 'an unknown token' => 'not-a-token'] as $what => $bearer) {
      $response = $this->post($bearer, $initialize);
      $this->assertSame(401, $response->getStatusCode(), "$what was taken.");
      $challenge = (string) $response->headers->get('WWW-Authenticate');
      $this->assertStringContainsString('error="invalid_token"', $challenge, "The 401 for $what does not call it invalid.");
      $this->assertStringContainsString('resource_metadata="', $challenge, "The 401 for $what no longer says where to log in.");
    }

    $none = $this->post('', $initialize);
    $this->assertSame(401, $none->getStatusCode());
    $this->assertStringNotContainsString('error=', (string) $none->headers->get('WWW-Authenticate'), 'A request with no token got an error code.');
    $this->assertStringContainsString('resource_metadata="', (string) $none->headers->get('WWW-Authenticate'));
  }

  /**
   * A 401 names the scopes to ask for, as scopes_supported does.
   *
   * MCP's authorization spec (2026-07-28): a server SHOULD put `scope` in
   * the 401's WWW-Authenticate, and a client asks for that before it falls
   * back to scopes_supported. No scope mapped: none named.
   */
  public function testA401NamesTheScopesToAskFor(): void {
    $initialize = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]];
    $challenge = (string) $this->post('', $initialize)->headers->get('WWW-Authenticate');
    $this->assertStringContainsString(', scope="mcp:write"', $challenge);

    $this->config('mcp_tools_oauth.settings')->set('scopes', ['write' => [], 'admin' => []])->save();
    $challenge = (string) $this->post('', $initialize)->headers->get('WWW-Authenticate');
    $this->assertStringNotContainsString('scope=', $challenge, 'A 401 named a scope while none is mapped.');
    $this->assertStringContainsString('resource_metadata="', $challenge);
  }

  /**
   * A token Simple OAuth does not take gets a 401 that says where to log in.
   */
  public function testABadTokenIsToldWhereToLogIn(): void {
    $response = $this->post('not-a-token', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
    $this->assertSame(401, $response->getStatusCode());
    $this->assertStringContainsString('resource_metadata="', (string) $response->headers->get('WWW-Authenticate'));

    $metadata = json_decode((string) $this->container->get('http_kernel')->handle(Request::create('/.well-known/oauth-protected-resource'))->getContent(), TRUE);
    $this->assertStringEndsWith('/_mcp_tools', $metadata['resource']);
    $this->assertNotEmpty($metadata['authorization_servers']);
    $this->assertSame(['mcp:write'], $metadata['scopes_supported']);

    $server = json_decode((string) $this->container->get('http_kernel')->handle(Request::create('/.well-known/oauth-authorization-server'))->getContent(), TRUE);
    $this->assertStringEndsWith('/oauth/token', $server['token_endpoint']);
    $this->assertStringEndsWith('/oauth/authorize', $server['authorization_endpoint']);
  }

}
