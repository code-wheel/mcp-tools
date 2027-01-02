<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\mcp_tools_remote\Controller\McpToolsRemoteController;
use Drupal\Core\Access\AccessResult;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An API key sent as "Authorization: Bearer" reaches the endpoint.
 *
 * The request goes through Drupal's HTTP kernel, so through its
 * authentication providers. Simple OAuth's provider is global and takes
 * every request with a Bearer header unless the route opts out: on a site
 * with Simple OAuth (MCP Server's OAuth, Agent Access) our API key was
 * refused as a broken OAuth token before our controller saw it.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_remote')]
final class BearerKeyKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote'];

  /**
   * The API key the requests carry.
   */
  private string $key = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools', 'mcp_tools_remote']);
    // uid 1 first, then the account the endpoint runs as.
    $this->createUser();
    $runner = $this->createUser();
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', (int) $runner->id())->save();
    $this->key = $this->container->get('mcp_tools_remote.api_key_manager')->createKey('test', ['read'])['api_key'];
  }

  /**
   * Sends an MCP initialize request with the key in the given header.
   */
  private function initialize(string $header, string $value): string {
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], json_encode([
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]));
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set($header, $value);
    $response = $this->container->get('http_kernel')->handle($request);
    $body = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode(), substr($body, 0, 300));
    return $body;
  }

  /**
   * Without Simple OAuth: both ways of sending the key reach the server.
   */
  public function testTheKeyReachesTheServer(): void {
    $this->container->get('router.builder')->rebuild();
    $this->assertStringContainsString('serverInfo', $this->initialize('Authorization', 'Bearer ' . $this->key));
    $this->assertStringContainsString('serverInfo', $this->initialize('X-MCP-Api-Key', $this->key));
  }

  /**
   * A line of the IP list that is no address matches nobody.
   *
   * "10.0.0.0/" and "10.0.0.0/abc" counted as 0 bits, which is every IPv4
   * address, and "/33" threw. A list with wrong lines only is not an empty
   * list: it lets nobody in.
   */
  public function testAWrongLineOfTheIpListMatchesNobody(): void {
    $this->container->get('router.builder')->rebuild();
    $cases = [
      '10.0.0.0/' => 404,
      '10.0.0.0/abc' => 404,
      '10.0.0.0/33' => 404,
      '10.0.0.0/255.255.255.0' => 404,
      '0' => 404,
      '::/129' => 404,
      '127.0.0.1' => 200,
      '127.0.0.0/8' => 200,
    ];
    $got = [];
    foreach (array_keys($cases) as $line) {
      $line = (string) $line;
      $got[$line] = $this->statusWithIpList([$line]);
    }
    $this->assertSame($cases, $got);
    $this->assertSame(200, $this->statusWithIpList(['10.0.0.0/', '127.0.0.1']), 'A right line beside a wrong one still counts.');
  }

  /**
   * The HTTP status of an initialize request from 127.0.0.1 under a list.
   */
  private function statusWithIpList(array $list): int {
    $this->config('mcp_tools_remote.settings')->set('allowed_ips', $list)->save();
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], json_encode([
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]));
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set('Authorization', 'Bearer ' . $this->key);
    return $this->container->get('http_kernel')->handle($request)->getStatusCode();
  }

  /**
   * With Simple OAuth on, the Bearer key still reaches the server.
   */
  public function testTheKeyReachesTheServerOnASiteWithSimpleOauth(): void {
    if (!$this->container->get('extension.list.module')->exists('simple_oauth')) {
      $this->markTestSkipped('Needs simple_oauth in the codebase (the eval site has it).');
    }
    $this->enableModules(['serialization', 'options', 'path_alias', 'file', 'image', 'consumers', 'simple_oauth']);
    // Simple OAuth finds the route by its path, through the aliases: a site
    // has the table, and without it the opt-out is never read.
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->container->get('router.builder')->rebuild();
    $this->assertStringContainsString('serverInfo', $this->initialize('Authorization', 'Bearer ' . $this->key));
  }

  /**
   * The sessions of a key are in a folder of this account alone.
   *
   * The folder is in the temporary folder every account of the server
   * shares; its name was the hash of the site's path and the key, which
   * others can know, and the SDK made it writable by the group (audit of
   * 1.0.0-beta43).
   */
  public function testTheSessionFolderIsPrivate(): void {
    $controller = McpToolsRemoteController::create($this->container);
    $folder = (new \ReflectionMethod($controller, 'sessionFolder'))->invoke($controller, 'client-a');
    $known = 'mcp_tools_remote_sessions_' . substr(hash('sha256', $this->container->getParameter('app.root') . "\0client-a"), 0, 24);
    $this->assertNotSame($known, basename($folder), 'The folder is named by what others can know.');
    $this->assertDirectoryExists($folder);
    $this->assertSame(0700, fileperms($folder) & 0777, 'The session folder is open to other accounts.');
    $this->assertNotSame($folder, (new \ReflectionMethod($controller, 'sessionFolder'))->invoke($controller, 'client-b'));
    @rmdir($folder);
  }

  /**
   * A profile's permission callback is asked as the account calls run as.
   *
   * It was asked before the switch, as the anonymous user of the HTTP
   * request: a profile that keeps out one account let it in (audit of
   * 1.0.0-beta43).
   */
  public function testAProfileIsAskedAsTheAccountTheCallsRunAs(): void {
    $this->container->get('router.builder')->rebuild();
    $this->config('mcp_tools.servers')->set('servers', [
      'locked' => ['name' => 'Locked', 'permission_callback' => self::class . '::notTheRunner'],
    ])->save();
    $this->config('mcp_tools_remote.settings')->set('server_id', 'locked')->save();
    $this->container->get('state')->set('mcp_tools_remote_test.runner', (int) $this->config('mcp_tools_remote.settings')->get('uid'));

    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], json_encode([
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]));
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set('X-MCP-Api-Key', $this->key);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(403, $response->getStatusCode(), 'A profile that keeps out the account the calls run as let it in: ' . substr((string) $response->getContent(), 0, 200));
  }

  /**
   * A profile's permission callback: everyone but the account calls run as.
   */
  public static function notTheRunner(): AccessResult {
    return AccessResult::allowedIf((int) \Drupal::currentUser()->id() !== (int) \Drupal::state()->get('mcp_tools_remote_test.runner'));
  }

  /**
   * Several messages in one request are refused, on every SDK.
   *
   * SDK 0.10 refuses them; an older one ran them one after the other, and
   * after a call that rebuilt the container the next ran with the site's
   * default scopes and without a login token's limits (audit before 1.0.0).
   */
  public function testSeveralMessagesInOneRequestAreRefused(): void {
    $this->container->get('router.builder')->rebuild();
    $message = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
    $bodies = [
      json_encode([$message, $message]),
      " \n" . json_encode([$message]),
      // To an SDK before 0.10 an object with these keys is a list as well.
      json_encode(['0' => $message, '1' => $message], JSON_FORCE_OBJECT),
      ' ' . json_encode(['0' => $message], JSON_FORCE_OBJECT),
    ];
    foreach ($bodies as $body) {
      $response = $this->post($body);
      $this->assertSame(400, $response->getStatusCode(), (string) $response->getContent());
      $said = json_decode((string) $response->getContent(), TRUE);
      $this->assertSame(-32600, $said['error']['code'] ?? NULL);
      $this->assertStringContainsString('one message', $said['error']['message']);
    }
  }

  /**
   * An object after a space is one message, on every SDK.
   *
   * SDK 0.6 took each value of it for a message of its own.
   */
  public function testAnObjectAfterASpaceIsOneMessage(): void {
    $this->container->get('router.builder')->rebuild();
    $message = [
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ];
    $response = $this->post(" \n" . json_encode($message));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertStringContainsString('"result"', (string) $response->getContent());

    $response = $this->post(' ' . json_encode(['a' => $message, 'b' => $message]));
    $this->assertStringNotContainsString('"result"', (string) $response->getContent(), 'Two messages in one object were run.');
  }

  /**
   * Posts a body to the endpoint, with the key.
   */
  private function post(string $body): Response {
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], $body);
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set('Authorization', 'Bearer ' . $this->key);
    return $this->container->get('http_kernel')->handle($request);
  }

}
