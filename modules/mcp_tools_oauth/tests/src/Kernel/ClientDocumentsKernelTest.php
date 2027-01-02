<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_oauth\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;
use Drupal\mcp_tools_oauth\Cimd\DocumentFetcher;
use Drupal\mcp_tools_oauth\Hook\McpToolsOauthHooks;
use Drupal\simple_oauth\Entities\UserEntity;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A client nobody registered logs in by its client ID metadata document.
 *
 * MCP 2026-07-28 names this in place of dynamic client registration;
 * Simple OAuth has neither, so every client was made by hand (lead 7 of
 * the second look, 2026-11-28). Off by default. On, the site fetches the
 * document only from hosts it named and only from a public address, takes
 * only a public client with https or localhost redirect addresses, and
 * gives it only the scopes it named.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_oauth')]
final class ClientDocumentsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  private const CLIENT = 'https://app.example/oauth/client.json';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'image', 'options', 'serialization', 'path_alias',
    'consumers', 'simple_oauth', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_content', 'mcp_tools_oauth',
  ];

  /**
   * The answers the client's host gives, in order.
   */
  private MockHandler $answers;

  /**
   * The requests this site made to the client's host.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $asked = [];

  /**
   * The fetcher, with the addresses the host name resolves to.
   */
  private DocumentFetcher $fetcher;

  /**
   * The account that allows the client.
   */
  private object $editor;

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

    // uid 1 first, then the account API keys run as, then the editor.
    $this->createUser();
    $runner = $this->createUser();
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $this->grantPermissions(Role::load('editor'), ['access content', 'mcp_tools use content']);
    $this->editor = $this->createUser();
    $this->editor->addRole('editor');
    $this->editor->save();
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', (int) $runner->id())->save();

    foreach (['mcp:use', 'site:admin'] as $name) {
      Oauth2Scope::create([
        'name' => $name,
        'description' => $name,
        'grant_types' => ['authorization_code' => ['status' => TRUE, 'description' => $name]],
        'umbrella' => FALSE,
        'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
        'granularity_configuration' => ['role' => 'editor'],
      ])->save();
    }
    $this->container->get('router.builder')->rebuild();

    // The client's host: its answers are queued by the test, and its name
    // resolves to a public address unless the test says otherwise.
    $this->answers = new MockHandler();
    $stack = HandlerStack::create($this->answers);
    $stack->push(Middleware::history($this->asked));
    $this->fetcher = new class(new Client(['handler' => $stack])) extends DocumentFetcher {

      /**
       * What the host name resolves to.
       *
       * @var string[]
       */
      public array $ips = ['93.184.216.34'];

      /**
       * {@inheritdoc}
       */
      protected function addresses(string $host): array {
        return $this->ips;
      }

    };
    $this->container->set('mcp_tools_oauth.cimd_fetcher', $this->fetcher);
  }

  /**
   * Turns client documents on for the test's host and scope.
   */
  private function turnOn(array $hosts = ['app.example'], array $scopes = ['mcp:use']): void {
    $this->config('mcp_tools_oauth.settings')->set('cimd', ['enabled' => TRUE, 'hosts' => $hosts, 'scopes' => $scopes])->save();
  }

  /**
   * Queues one answer of the client's host: a document, or a status.
   */
  private function answer(array|string|int $document = [], array $headers = []): void {
    if (is_int($document)) {
      $this->answers->append(new PsrResponse($document, ['Location' => 'https://elsewhere.example/client.json']));
      return;
    }
    $body = is_string($document) ? $document : (string) json_encode($document + [
      'client_id' => self::CLIENT,
      'client_name' => 'Demo App',
      'redirect_uris' => ['https://app.example/callback', 'http://127.0.0.1:3000/callback'],
    ]);
    $this->answers->append(new PsrResponse(200, $headers + ['Content-Type' => 'application/json'], $body));
  }

  /**
   * The client as Simple OAuth finds it, or NULL.
   */
  private function client(string $clientId = self::CLIENT): ?object {
    return $this->container->get('simple_oauth.repositories.client')->getClientEntity($clientId);
  }

  /**
   * The client record with a client ID, or NULL.
   */
  private function record(string $clientId = self::CLIENT): ?object {
    $storage = $this->container->get('entity_type.manager')->getStorage('consumer');
    $storage->resetCache();
    $found = $storage->loadByProperties(['client_id' => $clientId]);
    return reset($found) ?: NULL;
  }

  /**
   * Makes what was fetched old, so the next lookup fetches again.
   *
   * @param int $age
   *   With more than 0: the last good fetch was this many seconds ago.
   */
  private function expire(int $age = 0): void {
    $store = $this->container->get('keyvalue')->get(CimdClients::COLLECTION);
    $record = $store->get(CimdClients::key(self::CLIENT));
    $store->set(CimdClients::key(self::CLIENT), ['expires' => 0] + ($age > 0 ? ['fetched' => time() - $age] : []) + $record);
  }

  /**
   * The lookups after this come from this address.
   */
  private function from(string $ip): void {
    $stack = $this->container->get('request_stack');
    $request = Request::create('/oauth/authorize', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
    $request->setSession($stack->getCurrentRequest()->getSession());
    $stack->push($request);
  }

  /**
   * A token of the client, of one kind: its ID.
   */
  private function token(string $bundle): int {
    $token = $this->container->get('entity_type.manager')->getStorage('oauth2_token')->create([
      'bundle' => $bundle,
      'auth_user_id' => $this->editor->id(),
      'client' => $this->record()->id(),
      'value' => bin2hex(random_bytes(16)),
      'expire' => time() + 3600,
      'status' => TRUE,
    ]);
    $token->save();
    return (int) $token->id();
  }

  /**
   * Whether a token is still there.
   */
  private function tokenThere(int $id): bool {
    $storage = $this->container->get('entity_type.manager')->getStorage('oauth2_token');
    $storage->resetCache();
    return $storage->load($id) !== NULL;
  }

  /**
   * Off unless turned on, and on only with a host and a scope.
   */
  public function testOffUnlessTheSiteTurnsItOn(): void {
    $this->answer();
    $this->assertNull($this->client(), 'A client was taken with the setting off.');
    $this->turnOn([], ['mcp:use']);
    $this->assertNull($this->client(), 'A client was taken with no host named.');
    $this->turnOn(['app.example'], []);
    $this->assertNull($this->client(), 'A client was taken with no scope named.');
    $this->assertCount(0, $this->asked, 'The site fetched with the setting off.');
    $this->assertNull($this->record());
    $metadata = json_decode((string) $this->container->get('http_kernel')->handle(Request::create('/.well-known/oauth-authorization-server'))->getContent(), TRUE);
    $this->assertArrayNotHasKey('client_id_metadata_document_supported', $metadata);
  }

  /**
   * The client record is made from the document, and kept in step with it.
   */
  public function testAClientIsMadeFromItsDocument(): void {
    $this->turnOn();
    $this->answer(['grant_types' => ['authorization_code', 'refresh_token', 'client_credentials']]);
    $this->assertNotNull($this->client(), 'The client was not taken.');

    $record = $this->record();
    $this->assertSame('Demo App (app.example)', $record->label(), 'The host is not part of the name a person sees.');
    $this->assertFalse((bool) $record->get('confidential')->value);
    $this->assertTrue((bool) $record->get('pkce')->value);
    $this->assertFalse((bool) $record->get('remember_approval')->value, 'An earlier yes is kept for a client that can be played from localhost.');
    $this->assertFalse((bool) $record->get('automatic_authorization')->value);
    $this->assertSame(['authorization_code', 'refresh_token'], array_column($record->get('grant_types')->getValue(), 'value'), 'A grant this site does not give such a client was taken.');
    $this->assertSame(['https://app.example/callback', 'http://127.0.0.1:3000/callback'], array_column($record->get('redirect')->getValue(), 'value'));
    $this->assertTrue($record->get('secret')->isEmpty());

    // How it was asked: no redirect followed, JSON asked for.
    $this->assertCount(1, $this->asked);
    $this->assertFalse($this->asked[0]['options']['allow_redirects']);
    $this->assertSame('application/json', $this->asked[0]['request']->getHeaderLine('Accept'));
    $this->assertSame('', $this->asked[0]['request']->getHeaderLine('Cookie'));

    // Not fetched again while it is fresh.
    $this->assertNotNull($this->client());
    $this->assertCount(1, $this->asked, 'The document was fetched again at once.');

    // Old: fetched again, and a changed document changes the record.
    $this->expire();
    $this->answer(['redirect_uris' => ['https://app.example/callback2']]);
    $this->assertNotNull($this->client());
    $this->assertCount(2, $this->asked);
    $this->assertSame(['https://app.example/callback2'], array_column($this->record()->get('redirect')->getValue(), 'value'));

    // A long address: what is kept of it is found again (the store's keys
    // are shorter than a client ID may be).
    $long = 'https://app.example/' . str_repeat('a', 220) . '.json';
    $this->answer(['client_id' => $long]);
    $this->assertNotNull($this->client($long), 'A client with a long address was not taken.');
    $this->assertTrue($this->container->get('mcp_tools_oauth.cimd_clients')->isManaged($long));
    $this->assertNotNull($this->client($long));
    $this->assertCount(3, $this->asked, 'The long address was fetched again at once.');

    $metadata = json_decode((string) $this->container->get('http_kernel')->handle(Request::create('/.well-known/oauth-authorization-server'))->getContent(), TRUE);
    $this->assertTrue($metadata['client_id_metadata_document_supported'] ?? NULL);
    $this->assertContains('mcp:use', $metadata['scopes_supported']);
  }

  /**
   * Addresses that are never asked.
   */
  public function testAddressesThatAreNotAsked(): void {
    $this->turnOn(['app.example', 'intranet.example']);
    $never = [
      'https://other.example/client.json' => 'a host the site did not name',
      'http://app.example/client.json' => 'not https',
      'https://app.example/' => 'no path',
      'https://app.example' => 'no path at all',
      'https://app.example/a/../client.json' => 'a dot segment',
      'https://app.example/a/%2e%2e/client.json' => 'an encoded dot segment',
      'https://user:pw@app.example/client.json' => 'a user name',
      'https://app.example/client.json#x' => 'a fragment',
      'https://APP.example/client.json' => 'a host not in lower case',
      'https://93.184.216.34/client.json' => 'an IP address',
      'https://app.example/' . str_repeat('a', 250) => 'too long for the record',
    ];
    foreach ($never as $clientId => $why) {
      $this->assertNull($this->client($clientId), "Taken: $why.");
    }
    $this->assertCount(0, $this->asked, 'One of them was fetched.');

    // A named host whose name leads into the site's own network.
    foreach (['10.0.0.5', '127.0.0.1', '169.254.169.254', '100.100.100.200'] as $inner) {
      $this->fetcher->ips = ['93.184.216.34', $inner];
      $this->assertNull($this->client('https://intranet.example/client.json'), "A host with the address $inner was asked.");
    }
    $this->assertCount(0, $this->asked, 'An inner address was asked.');
  }

  /**
   * Documents that are not taken: fetched, and no client made.
   */
  public function testDocumentsThatAreNotTaken(): void {
    $this->turnOn();
    $bad = [
      'another client_id' => ['client_id' => 'https://app.example/other.json'],
      'a secret' => ['client_secret' => 's3cret'],
      'a login with a shared secret' => ['token_endpoint_auth_method' => 'client_secret_basic'],
      'a login this site does not have' => ['token_endpoint_auth_methods_supported' => ['private_key_jwt']],
      'no name' => ['client_name' => ' '],
      'no redirect address' => ['redirect_uris' => []],
      'a redirect to another site without https' => ['redirect_uris' => ['http://evil.example/callback']],
      'a redirect to an app scheme' => ['redirect_uris' => ['myapp://callback']],
      'a redirect with a fragment' => ['redirect_uris' => ['https://app.example/callback#x']],
      'only a grant this site does not give' => ['grant_types' => ['client_credentials']],
      'no code response' => ['response_types' => ['token']],
    ];
    // Each from another requester: one may ask for five first fetches a
    // minute (testFetchesAnybodyCanAskForAreLimited).
    $n = 0;
    foreach ($bad as $why => $document) {
      $this->from('198.51.100.' . ++$n);
      $this->answer($document);
      $this->assertNull($this->client(), "Taken with $why.");
    }
    // Not a 200: a redirect is not followed.
    $this->from('203.0.113.1');
    $this->answer(302);
    $this->assertNull($this->client(), 'A redirect was followed.');
    $this->answer(404);
    $this->assertNull($this->client());
    $this->from('203.0.113.2');
    $this->answer('<html>not json</html>');
    $this->assertNull($this->client(), 'Something that is not JSON was taken.');
    $this->answer('"just a text"');
    $this->assertNull($this->client());
    $this->answer(['padding' => str_repeat('x', DocumentFetcher::MAX_BYTES)]);
    $this->assertNull($this->client(), 'A document larger than the limit was taken.');

    $this->assertCount(count($bad) + 5, $this->asked, 'Each was asked once, and nothing after a refusal.');
    $this->assertNull($this->record(), 'A refused document left a client record.');
  }

  /**
   * A document that goes away ends the client; a host that is down does not.
   */
  public function testADocumentThatGoesAway(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());

    // The host is down for now: what was good is kept.
    $this->expire();
    $this->answer(503);
    $this->assertNotNull($this->client(), 'A host that is down for a moment ended the client.');
    $this->assertNotNull($this->record());

    // Down for more than a day: what was good then is not kept for ever
    // (cloud review, 2026-11-28: each failed fetch kept it a minute more).
    $this->expire(86401);
    $this->answer(503);
    $this->assertNull($this->client(), 'A client whose document has not been fetched for a day still logs in.');
    $this->assertNull($this->record(), 'The client record outlived a day without its document.');

    // The document is gone: so is the client.
    $this->answer();
    $this->assertNotNull($this->client());
    $this->expire();
    $this->answer(404);
    $this->assertNull($this->client(), 'The client outlived its document.');
    $this->assertNull($this->record(), 'The client record outlived its document.');
  }

  /**
   * What anybody can make the site fetch is limited; known clients are not.
   *
   * Cloud review, 2026-11-28: one requester could use up a host's fetches
   * with made-up addresses. New clients of that host were then refused,
   * and a client the site knew was not fetched again: its old document
   * was kept for as long as that went on.
   */
  public function testFetchesAnybodyCanAskForAreLimited(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());

    // One requester, with addresses of one IPv6 /64: five first fetches
    // a minute.
    for ($i = 0; $i < 8; $i++) {
      $this->answer(404);
    }
    for ($i = 0; $i < 8; $i++) {
      $this->from($i < 3 ? '2001:db8::1' : '2001:db8::2');
      $this->assertNull($this->client("https://app.example/made-up-$i.json"));
    }
    $this->answers->reset();
    $this->assertCount(1 + 5, $this->asked, 'One requester made the site fetch more than five documents in a minute.');

    // Another requester is still asked for.
    $this->from('198.51.100.7');
    $this->answer(404);
    $this->assertNull($this->client('https://app.example/other.json'));
    $this->assertCount(7, $this->asked, 'Another requester was held up by the first.');

    // The host's first fetches are all used up: the client the site knows
    // is fetched again when its record is old, all the same.
    $flood = $this->container->get('flood');
    for ($i = 0; $i < 30; $i++) {
      $flood->register('mcp_tools_oauth.cimd_fetch', 60, 'app.example');
    }
    $this->from('192.0.2.1');
    $this->assertNull($this->client('https://app.example/new.json'));
    $this->assertCount(7, $this->asked, 'A first fetch went past the limit of the host.');
    $this->expire();
    $this->answer(['redirect_uris' => ['https://app.example/callback2']]);
    $this->assertNotNull($this->client());
    $this->assertCount(8, $this->asked, 'A client the site knows was not fetched again while the first fetches of its host were used up.');
    $this->assertSame(['https://app.example/callback2'], array_column($this->record()->get('redirect')->getValue(), 'value'));
  }

  /**
   * Only a change of where a login may go saves the client record.
   *
   * Simple OAuth ends a client's access tokens when its record is saved,
   * for every user of that app. A new name alone saved it (cloud review,
   * 2026-11-28).
   */
  public function testOnlyWhereALoginGoesSavesTheRecord(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    $access = $this->token('access_token');

    $this->expire();
    $this->answer(['client_name' => 'Demo App, renamed']);
    $this->assertNotNull($this->client());
    $this->assertTrue($this->tokenThere($access), 'A new name of the app ended its tokens.');
    $this->assertSame('Demo App (app.example)', $this->record()->label());

    $this->expire();
    $this->answer(['client_name' => 'Demo App, renamed', 'redirect_uris' => ['https://app.example/callback2']]);
    $this->assertNotNull($this->client());
    $this->assertFalse($this->tokenThere($access), 'A token outlived a change of where the login goes.');
    $this->assertSame('Demo App, renamed (app.example)', $this->record()->label());
  }

  /**
   * A change of the scopes reaches the clients made here when it is saved.
   *
   * A client gets its record's scopes when it asks for none. A scope taken
   * away was given on until the document was next fetched, and a refresh
   * token kept it (cloud review, 2026-11-28).
   */
  public function testAChangeOfTheScopesReachesTheClients(): void {
    $this->turnOn(['app.example'], ['mcp:use', 'site:admin']);
    $this->answer();
    $this->assertNotNull($this->client());
    $scopes = function (): array {
      $ids = array_column($this->record()->get('authorization_code_scopes')->getValue(), 'scope_id');
      $names = array_map(fn(string $id): string => (string) Oauth2Scope::load($id)?->getName(), $ids);
      sort($names);
      return $names;
    };
    $this->assertSame(['mcp:use', 'site:admin'], $scopes());
    $refresh = $this->token('refresh_token');

    // Taken away: gone from the record, and the client's tokens with it.
    $this->turnOn(['app.example'], ['mcp:use']);
    $this->assertSame(['mcp:use'], $scopes(), 'A scope taken away is still given to a client that asks for none.');
    $this->assertFalse($this->tokenThere($refresh), 'A refresh token outlived the scope taken away.');
    $this->assertCount(1, $this->asked, 'The document was fetched for a change of the setting.');

    // Added: in the record; the refresh tokens stay.
    $refresh = $this->token('refresh_token');
    $this->turnOn(['app.example'], ['mcp:use', 'site:admin']);
    $this->assertSame(['mcp:use', 'site:admin'], $scopes());
    $this->assertTrue($this->tokenThere($refresh), 'A scope added ended the refresh tokens.');
  }

  /**
   * A login that names no redirect address: the consent page says where.
   *
   * The OAuth server sends such a login to the client's one redirect
   * address. The page showed no host and no warning (cloud review,
   * 2026-11-28).
   */
  public function testTheConsentPageWithoutARedirectAddress(): void {
    $this->turnOn();
    $this->answer(['redirect_uris' => ['http://127.0.0.1:3000/callback']]);
    $this->assertNotNull($this->client());
    $server = $this->container->get('simple_oauth.server.authorization_server.factory')->get($this->record());
    $query = $this->login();
    unset($query['redirect_uri']);
    $request = $server->validateAuthorizationRequest($this->container->get('psr7.http_message_factory')->createRequest(Request::create('/oauth/authorize', 'GET', $query)));
    $page = [];
    $this->container->get(McpToolsOauthHooks::class)->consentPage($page, (new FormState())->addBuildInfo('args', [$server, $request]));
    $shown = strip_tags(implode(' | ', array_map('strval', $page['mcp_tools_oauth_client']['#items'] ?? [])));
    $this->assertStringContainsString('sent to 127.0.0.1', $shown, 'The consent page does not say where the login goes.');
    $this->assertCount(3, $page['mcp_tools_oauth_client']['#items'], 'A login that goes to this computer has no warning.');
  }

  /**
   * The setting decides at every use, also for a client made earlier.
   */
  public function testTurnedOffEndsTheClient(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    $clients = $this->container->get('mcp_tools_oauth.cimd_clients');
    $this->assertTrue($clients->isManaged(self::CLIENT));

    // A client a person made by hand under such an address is not ours.
    Consumer::create(['client_id' => 'https://app.example/by-hand', 'label' => 'By hand', 'grant_types' => ['authorization_code']])->save();

    // The site takes the host away: the client record goes, and with it
    // its tokens. It did not come back when the host was named again.
    $this->turnOn(['another.example']);
    $this->assertNull($this->client(), 'A client of a host the site took away still logs in.');
    $this->assertFalse($clients->isManaged(self::CLIENT));
    $this->assertFalse($this->container->get('simple_oauth.repositories.client')->validateClient(self::CLIENT, NULL, 'authorization_code'));
    $this->assertNull($this->record(), 'The client record outlived the setting.');
    $this->assertNotNull($this->record('https://app.example/by-hand'), 'A client made by hand went with the setting.');

    $this->turnOn();
    $this->assertNotNull($this->client('https://app.example/by-hand'), 'A client made by hand was lost.');
    $this->assertFalse($clients->isManaged('https://app.example/by-hand'));
    $this->assertCount(1, $this->asked, 'A document was fetched for a client made by hand.');

    // Turned off: the same.
    $this->answer();
    $this->assertNotNull($this->client());
    $this->config('mcp_tools_oauth.settings')->set('cimd.enabled', FALSE)->save();
    $this->assertNull($this->record(), 'The client record outlived turning this off.');

    // Uninstall: the clients made here go.
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    $this->assertSame(1, $clients->removeAll());
    $this->assertNull($this->record());
    $this->assertNotNull($this->record('https://app.example/by-hand'));
  }

  /**
   * The query of a login request of the client.
   */
  private function login(array $change = [], string $verifier = ''): array {
    return $change + [
      'response_type' => 'code',
      'client_id' => self::CLIENT,
      'redirect_uri' => 'https://app.example/callback',
      'scope' => 'mcp:use',
      'state' => 'st4te',
      'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier ?: str_repeat('v', 64), TRUE)), '+/', '-_'), '='),
      'code_challenge_method' => 'S256',
    ];
  }

  /**
   * Simple OAuth's own login page takes the client, and its limits hold.
   */
  public function testTheLoginPage(): void {
    $this->turnOn();
    $this->answer();
    $kernel = $this->container->get('http_kernel');

    // A good request of a visitor who is not logged in: on to the login
    // form. Simple OAuth checks the client, its redirect address and the
    // scope before that.
    $response = $kernel->handle(Request::create('/oauth/authorize', 'GET', $this->login()));
    $this->assertSame(302, $response->getStatusCode(), substr((string) $response->getContent(), 0, 300));
    $this->assertStringContainsString('/user/login', (string) $response->headers->get('Location'));
    $this->assertStringNotContainsString('iss=', (string) $response->headers->get('Location'), 'The way to the login form got an iss.');

    // A redirect address the document does not name.
    $response = $kernel->handle(Request::create('/oauth/authorize', 'GET', $this->login(['redirect_uri' => 'https://evil.example/callback'])));
    $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), 'A redirect address the document does not name was taken.');
    $this->assertStringNotContainsString('evil.example', (string) $response->headers->get('Location'));

    // A scope the site did not name for such clients.
    $response = $kernel->handle(Request::create('/oauth/authorize', 'GET', $this->login(['scope' => 'mcp:use site:admin'])));
    $this->assertSame(400, $response->getStatusCode(), 'A scope the site did not name for such clients was taken.');
    $this->assertStringContainsString('invalid_scope', (string) $response->getContent());

    // A client the site does not know.
    $response = $kernel->handle(Request::create('/oauth/authorize', 'GET', $this->login(['client_id' => 'https://other.example/client.json'])));
    $this->assertGreaterThanOrEqual(400, $response->getStatusCode());

    // A client a person made by hand under an address on a named host is
    // Simple OAuth's alone: the scopes for clients known by a document do
    // not limit it.
    Consumer::create([
      'client_id' => 'https://app.example/by-hand',
      'label' => 'By hand',
      'grant_types' => ['authorization_code'],
      'redirect' => ['https://app.example/callback'],
      'secret' => 'by-hand-secret',
    ])->save();
    $response = $kernel->handle(Request::create('/oauth/authorize', 'GET', $this->login(['client_id' => 'https://app.example/by-hand', 'scope' => 'site:admin'])));
    $this->assertSame(302, $response->getStatusCode(), 'A client made by hand was held to the scopes of clients known by a document: ' . substr((string) $response->getContent(), 0, 200));
  }

  /**
   * The whole login: a code, a token, and a call of the endpoint with it.
   */
  public function testATokenOfSuchAClientCallsTheEndpoint(): void {
    $this->turnOn();
    $this->answer(['grant_types' => ['authorization_code', 'refresh_token']]);
    $this->assertNotNull($this->client());
    $verifier = bin2hex(random_bytes(32));

    // The user's yes, as the consent form gives it to the server.
    $server = $this->container->get('simple_oauth.server.authorization_server.factory')->get($this->record());
    $request = $server->validateAuthorizationRequest($this->container->get('psr7.http_message_factory')->createRequest(Request::create('/oauth/authorize', 'GET', $this->login([], $verifier))));
    $user = new UserEntity();
    $user->setIdentifier((string) $this->editor->id());
    $request->setUser($user);
    $request->setAuthorizationApproved(TRUE);
    $location = $server->completeAuthorizationRequest($request, new PsrResponse())->getHeaderLine('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $back);
    $this->assertNotEmpty($back['code'] ?? '', $location);

    // The consent page says where the client is from and where the login
    // goes, and warns when that is this computer.
    $this->assertTrue($this->container->get('module_handler')->hasImplementations('form_simple_oauth_authorize_form_alter', 'mcp_tools_oauth'));
    $page = [];
    $state = (new FormState())->addBuildInfo('args', [$server, $request]);
    $this->container->get(McpToolsOauthHooks::class)->consentPage($page, $state);
    $shown = strip_tags(implode(' | ', array_map('strval', $page['mcp_tools_oauth_client']['#items'] ?? [])));
    $this->assertStringContainsString(self::CLIENT, $shown, 'The consent page does not show the address of the document.');
    $this->assertStringContainsString('sent to app.example', $shown, 'The consent page does not show where the login goes.');
    $this->assertCount(2, $page['mcp_tools_oauth_client']['#items']);
    $local = $server->validateAuthorizationRequest($this->container->get('psr7.http_message_factory')->createRequest(Request::create('/oauth/authorize', 'GET', $this->login(['redirect_uri' => 'http://127.0.0.1:3000/callback']))));
    $page = [];
    $this->container->get(McpToolsOauthHooks::class)->consentPage($page, (new FormState())->addBuildInfo('args', [$server, $local]));
    $this->assertCount(3, $page['mcp_tools_oauth_client']['#items'] ?? [], 'A login that goes to this computer has no warning.');

    // The answer to the client says who gave it.
    $route = $this->container->get('router.route_provider')->getRouteByName('oauth2_token.authorize');
    $current = Request::create('/oauth/authorize');
    $current->attributes->set(RouteObjectInterface::ROUTE_NAME, 'oauth2_token.authorize');
    $current->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $this->container->get('request_stack')->push($current);
    $event = new ResponseEvent($this->container->get('http_kernel'), $current, HttpKernelInterface::MAIN_REQUEST, new RedirectResponse($location));
    $this->container->get('mcp_tools_oauth.cimd_authorize_subscriber')->onResponse($event);
    parse_str((string) parse_url((string) $event->getResponse()->headers->get('Location'), PHP_URL_QUERY), $said);
    $this->assertSame(rtrim((string) $this->container->get('url_generator')->generateFromRoute('<front>', [], ['absolute' => TRUE]), '/'), $said['iss'] ?? NULL);
    $this->assertSame($back['code'], $said['code']);
    $this->container->get('request_stack')->pop();

    // A secret sent by a client that has none is refused.
    $form = ['grant_type' => 'authorization_code', 'client_id' => self::CLIENT, 'code' => $back['code'], 'redirect_uri' => 'https://app.example/callback', 'code_verifier' => $verifier];
    $kernel = $this->container->get('http_kernel');
    $refused = $kernel->handle(Request::create('/oauth/token', 'POST', $form + ['client_secret' => 'guess']));
    $this->assertGreaterThanOrEqual(400, $refused->getStatusCode(), 'A client known by its document logged in with a secret.');
    // With HTTP Basic, as a web server hands it to PHP: Simple OAuth moves
    // it into the form before the check (a guard, cloud review 2026-11-28).
    $refused = $kernel->handle(Request::create('/oauth/token', 'POST', $form, [], [], ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(self::CLIENT . ':guess')]));
    $this->assertGreaterThanOrEqual(400, $refused->getStatusCode(), 'A client known by its document logged in with a secret sent by HTTP Basic.');

    $response = $kernel->handle(Request::create('/oauth/token', 'POST', $form));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $token = (string) json_decode((string) $response->getContent(), TRUE)['access_token'];

    $this->assertSame(200, $this->initialize($token)->getStatusCode(), 'The endpoint refused the token of a client known by its document.');

    // The site takes the host away: the token is no longer taken, and is
    // gone with its client.
    $this->turnOn(['another.example']);
    $this->assertSame(401, $this->initialize($token)->getStatusCode(), 'The token outlived the setting.');
    $tokens = $this->container->get('entity_type.manager')->getStorage('oauth2_token');
    $tokens->resetCache();
    $this->assertSame([], $tokens->loadByProperties(['client_id' => self::CLIENT]), 'The tokens of the client outlived the setting.');
  }

  /**
   * Opens a session at the endpoint with a token.
   */
  private function initialize(string $bearer): object {
    $message = [
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ];
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], (string) json_encode($message));
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set('Authorization', 'Bearer ' . $bearer);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The client's address in other letters is not a way past its scopes.
   *
   * Simple OAuth finds a client ID whatever its letter case, and the limit
   * on scopes knew it only as the document has it: the same client, asked
   * for as HTTPS://... or with another case in its path, got any scope.
   */
  public function testTheAddressInAnotherCaseIsNotTheClient(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    $kernel = $this->container->get('http_kernel');
    foreach (['HTTPS://app.example/oauth/client.json', 'https://APP.example/oauth/client.json', 'https://app.example/OAuth/client.json'] as $variant) {
      $response = $kernel->handle(Request::create('/oauth/authorize', 'GET', $this->login(['client_id' => $variant, 'scope' => 'site:admin'])));
      $this->assertGreaterThanOrEqual(400, $response->getStatusCode(), "$variant got a scope the site does not give such clients: " . $response->headers->get('Location'));
      $this->assertNull($this->client($variant), "$variant was taken for the client.");
    }
    // The client itself is still taken.
    $this->assertNotNull($this->client());
  }

  /**
   * Nor once its host is taken away, while its record is still there.
   */
  public function testAnotherCaseOfATakenAwayClientIsRefused(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    // By settings.php, which removes no record.
    $GLOBALS['config']['mcp_tools_oauth.settings']['cimd']['hosts'] = ['another.example'];
    $this->container->get('config.factory')->reset('mcp_tools_oauth.settings');
    $this->assertNotNull($this->record());
    $clients = $this->container->get('simple_oauth.repositories.client');
    foreach ([self::CLIENT, 'HTTPS://app.example/oauth/client.json', 'https://app.example/OAuth/client.json'] as $variant) {
      $this->assertNull($this->client($variant), "$variant was taken for the client.");
      $this->assertFalse($clients->validateClient($variant, NULL, 'authorization_code'), "$variant passed as the client.");
    }

    // A client a person registered keeps Simple OAuth's own rule.
    Consumer::create(['client_id' => 'By-Hand', 'label' => 'By hand', 'grant_types' => ['authorization_code']])->save();
    $this->assertNotNull($this->client('by-hand'));
  }

  /**
   * A client an administrator unpublished stays so when its document changes.
   */
  public function testAnUnpublishedClientStaysUnpublished(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    $this->record()->set('status', FALSE)->save();

    $this->expire();
    $this->answer(['redirect_uris' => ['https://app.example/callback2']]);
    $this->assertNull($this->client(), 'A changed document published the client again.');
    $this->assertSame(['https://app.example/callback2'], array_column($this->record()->get('redirect')->getValue(), 'value'));
    $this->assertFalse((bool) $this->record()->get('status')->value);
  }

  /**
   * Nor does it come back when its document went away for a while.
   *
   * Who publishes the document decides that: gone once, then there again.
   */
  public function testAnUnpublishedClientStaysSoWhenItsDocumentWasGone(): void {
    $this->turnOn();
    $this->answer();
    $this->assertNotNull($this->client());
    $this->record()->set('status', FALSE)->save();

    foreach ([404 => 0, 503 => 86401] as $status => $age) {
      $this->expire($age);
      $this->answer($status);
      $this->assertNull($this->client());
      $this->assertNotNull($this->record(), "HTTP $status removed the client an administrator unpublished.");
      $this->expire();
      $this->answer();
      $this->assertNull($this->client(), "The client was published again after HTTP $status.");
      $this->assertFalse((bool) $this->record()->get('status')->value);
    }
  }

}
