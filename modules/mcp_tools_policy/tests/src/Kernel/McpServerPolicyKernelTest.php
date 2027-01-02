<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_policy\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ForeignToolTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use GuzzleHttp\Psr7\Response as HttpResponse;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Session\SessionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * MCP Tools' rules in front of MCP Server's HTTP endpoint.
 *
 * MCP Server runs a Tool API tool through its tool bridge. Nothing there
 * knows read-only mode, the scopes or the write limits of MCP Tools, and
 * nothing writes its audit line. This module is a middleware in MCP
 * Server's own stack (the place it documents for such rules) that asks
 * them before the call, and a listener that learns how the call ended.
 *
 * It needs MCP Server and its tool bridge on the site. Where they are not,
 * the test is skipped: the release harness runs it on a site that has them
 * and fails when it was skipped there.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class McpServerPolicyKernelTest extends KernelTestBase {

  use ForeignToolTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'dblog',
    'update',
    'serialization',
    'tool',
    'mcp_tools',
    'mcp_tools_cache',
    'mcp_server',
    'mcp_server_tool_bridge',
    'foreign_tool_test',
    'mcp_tools_policy',
  ];

  /**
   * What the next handler in the stack saw.
   *
   * @var string[]
   */
  private array $reachedServer = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists('Drupal\mcp_server\McpServerFactory') || !class_exists('Drupal\mcp_server_tool_bridge\Entity\McpToolConfig')) {
      $this->markTestSkipped('Needs MCP Server and MCP Server Tool Bridge on the site.');
    }
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    $this->setUpCurrentUser();
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      // A connection of MCP Server has no key of ours: it gets the default
      // scopes, as MCP Tools' own tools do when they are called through it.
      ->set('access.default_scopes', ['read', 'write'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->save();

    // What a site builder does on the bridge's form: expose three tools.
    $storage = $this->container->get('entity_type.manager')->getStorage('mcp_tool_config');
    foreach (['foreign_test_read', 'foreign_test_write', 'mcp_cache_clear_all'] as $tool) {
      $storage->create(['id' => $tool, 'tool_id' => $tool, 'status' => TRUE])->save();
    }
    $this->container->get('plugin.manager.mcp_server.tool')->clearCachedDefinitions();
  }

  /**
   * The name MCP Server gives a bridged tool on the wire.
   */
  private function wireName(string $tool): string {
    foreach ($this->container->get('plugin.manager.mcp_server.tool')->getDefinitions() as $name => $definition) {
      if (($definition->toolId ?? NULL) === $tool) {
        return (string) $name;
      }
    }
    $this->fail("MCP Server does not offer $tool.");
  }

  /**
   * Sends one POST body through the middleware.
   *
   * @return array{status: int, body: mixed, reached: bool}
   *   The HTTP status, the decoded body, and whether MCP Server got it.
   */
  private function post(array|string $payload, string $method = 'POST', array $headers = []): array {
    $json = is_string($payload) ? $payload : (string) json_encode($payload);
    $before = count($this->reachedServer);
    $handler = new class($this->reachedServer) implements RequestHandlerInterface {

      public function __construct(private array &$seen) {}

      /**
       * {@inheritdoc}
       */
      public function handle(ServerRequestInterface $request): ResponseInterface {
        // MCP Server reads the body after every middleware.
        $this->seen[] = (string) $request->getBody();
        return new HttpResponse(202);
      }

    };
    $response = $this->container->get('mcp_tools_policy.mcp_server')
      ->process(new ServerRequest($method, 'http://localhost/mcp', ['Content-Type' => 'application/json'] + $headers, $json), $handler);
    return [
      'status' => $response->getStatusCode(),
      'body' => json_decode((string) $response->getBody(), TRUE),
      'reached' => count($this->reachedServer) > $before,
    ];
  }

  /**
   * A tools/call message.
   */
  private function call(string $tool, int|string $id = 1, array $arguments = []): array {
    return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $this->wireName($tool), 'arguments' => $arguments]];
  }

  /**
   * Tells the module how a call ended, as the MCP SDK does.
   */
  private function ended(string $tool, int|string $id, bool $isError): void {
    $request = (new CallToolRequest($this->wireName($tool), []))->withId($id);
    $result = new CallToolResult([new TextContent('x')], $isError);
    $this->container->get('event_dispatcher')->dispatch(new (self::sdkEvent('ResponseEvent'))(new Response($id, $result), $request, $this->createStub(SessionInterface::class)));
  }

  /**
   * Read-only mode refuses a write before MCP Server sees it.
   */
  public function testReadOnlyModeRefusesAWrite(): void {
    $this->config('mcp_tools.settings')->set('access.read_only_mode', TRUE)->save();

    $answer = $this->post($this->call('foreign_test_write', 7));
    $this->assertFalse($answer['reached'], 'MCP Server did not get the call.');
    $this->assertSame(200, $answer['status']);
    // A tool result the client's model can read, with the call's id.
    $this->assertSame('2.0', $answer['body']['jsonrpc']);
    $this->assertSame(7, $answer['body']['id']);
    $this->assertTrue($answer['body']['result']['isError']);
    $this->assertSame('Access denied.', $answer['body']['result']['content'][0]['text']);
    $this->assertSame('text', $answer['body']['result']['content'][0]['type']);

    // Reading goes on, and MCP Server gets the body it was sent.
    $read = $this->call('foreign_test_read', 8);
    $answer = $this->post($read);
    $this->assertTrue($answer['reached']);
    $this->assertSame(202, $answer['status']);
    $this->assertSame(json_encode($read), end($this->reachedServer));
  }

  /**
   * Without the write scope a write is refused too.
   */
  public function testTheDefaultScopesDecide(): void {
    $this->config('mcp_tools.settings')->set('access.default_scopes', ['read'])->save();

    $this->assertFalse($this->post($this->call('foreign_test_write'))['reached']);
    $this->assertTrue($this->post($this->call('foreign_test_read'))['reached']);
  }

  /**
   * A write over the limit is refused, with the seconds to wait.
   */
  public function testTheWriteLimit(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 2)
      ->save();

    $this->assertTrue($this->post($this->call('foreign_test_write', 1))['reached']);
    $this->assertTrue($this->post($this->call('foreign_test_write', 2))['reached']);

    $answer = $this->post($this->call('foreign_test_write', 3));
    $this->assertFalse($answer['reached']);
    $this->assertSame(3, $answer['body']['id']);
    $this->assertTrue($answer['body']['result']['isError']);
    $text = $answer['body']['result']['content'][0]['text'];
    $this->assertStringContainsStringIgnoringCase('rate limit', $text);
    $this->assertMatchesRegularExpression('/Try again in \d+ seconds/', $text);

    // Reading is not limited.
    $this->assertTrue($this->post($this->call('foreign_test_read', 4))['reached']);
  }

  /**
   * A write that ran leaves an audit line, with how it ended.
   */
  public function testTheAuditLine(): void {
    $this->post($this->call('foreign_test_read', 1));
    $this->ended('foreign_test_read', 1, FALSE);
    $this->assertSame([], $this->auditLines(), 'A read leaves no line.');

    $this->post($this->call('foreign_test_write', 2, ['title' => 'x', 'password' => 'hunter2']));
    $this->assertSame([], $this->auditLines(), 'No line before the call has ended.');
    $this->ended('foreign_test_write', 2, FALSE);
    $lines = $this->auditLines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('run_write_tool on tool "foreign_test_write"', $lines[0]);
    $this->assertStringContainsString('"title":"x"', $lines[0]);
    $this->assertStringNotContainsString('hunter2', $lines[0]);

    // An answer for a call this module never let in writes nothing.
    $this->ended('foreign_test_write', 99, FALSE);
    $this->assertCount(1, $this->auditLines());
  }

  /**
   * A call refused before it ran did not run: its count comes back.
   *
   * The SDK says "invalid params" for an unknown tool or arguments that do
   * not fit, before the tool runs. An error while it runs is
   * testAnErrorWhileItRanKeepsTheCountAndSaysSo().
   */
  public function testAProtocolErrorGivesTheCountBack(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 1)
      ->save();

    $this->assertTrue($this->post($this->call('foreign_test_write', 1))['reached']);
    $request = (new CallToolRequest($this->wireName('foreign_test_write'), []))->withId(1);
    $this->container->get('event_dispatcher')->dispatch(new (self::sdkEvent('ErrorEvent'))(Error::forInvalidParams('Invalid parameters', 1), $request, $this->createStub(SessionInterface::class), NULL));

    $this->assertTrue($this->post($this->call('foreign_test_write', 2))['reached'], 'There is room for one write again.');
    $this->assertFalse($this->post($this->call('foreign_test_write', 3))['reached']);
    // No call ran, so no run line. The one the limit refused has its line.
    $lines = $this->auditLines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('refused_call on tool "foreign_test_write"', $lines[0]);
    $this->assertStringContainsString('"reason":"limit"', $lines[0]);
  }

  /**
   * A call that threw while it ran did run: its count stays, and its line.
   *
   * Every protocol error gave the count back and left no line, a write that
   * threw halfway among them (audit of 1.0.0-beta43). The SDK answers an
   * exception of the tool with an internal error.
   */
  public function testAnErrorWhileItRanKeepsTheCountAndSaysSo(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 1)
      ->save();

    $this->assertTrue($this->post($this->call('foreign_test_write', 1))['reached']);
    $request = (new CallToolRequest($this->wireName('foreign_test_write'), []))->withId(1);
    $this->container->get('event_dispatcher')->dispatch(new (self::sdkEvent('ErrorEvent'))(Error::forInternalError('Error while executing tool', 1), $request, $this->createStub(SessionInterface::class), NULL));

    $this->assertFalse($this->post($this->call('foreign_test_write', 2))['reached'], 'A write that threw while it ran was given back to the limit.');
    $lines = $this->auditLines();
    $ran = array_filter($lines, static fn(string $line): bool => str_contains($line, 'foreign_test_write') && !str_contains($line, 'refused_call'));
    $this->assertCount(1, $ran, 'A write that threw while it ran left no audit line: ' . implode("\n", $lines));
  }

  /**
   * What is not a call to a bridged tool of another module passes.
   */
  public function testEverythingElsePasses(): void {
    $this->config('mcp_tools.settings')->set('access.read_only_mode', TRUE)->save();

    // Not a POST, not JSON, not a call, a tool the bridge does not know.
    $this->assertTrue($this->post('', 'GET')['reached']);
    $this->assertTrue($this->post('not json')['reached']);
    $this->assertTrue($this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['reached']);
    $this->assertTrue($this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])['reached']);
    $this->assertTrue($this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'a_tool_of_mcp_server_itself', 'arguments' => []]])['reached']);

    // A tool of MCP Tools carries the rules itself: it refuses in its own
    // access check, so it is not judged here.
    $this->assertTrue($this->post($this->call('mcp_cache_clear_all', 3))['reached']);

    // So does the gateway's run: the tool it runs holds the rules there.
    $this->container->get('entity_type.manager')->getStorage('mcp_tool_config')->create(['id' => 'mcp_gateway_run', 'tool_id' => 'mcp_gateway_run', 'status' => TRUE])->save();
    $this->container->get('plugin.manager.mcp_server.tool')->clearCachedDefinitions();
    $this->assertTrue($this->post($this->call('mcp_gateway_run', 4, ['tool_name' => 'mcp_cache_clear_all']))['reached']);
  }

  /**
   * A request a browser on another site sends is refused.
   *
   * MCP Server took one with a valid session cookie (its beta7). The MCP
   * specification has a server check the Origin; MCP Tools' own endpoint
   * does. The site's own Origin, and no Origin, pass.
   */
  public function testAForeignOriginIsRefused(): void {
    $list = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
    $foreign = $this->post($list, 'POST', ['Origin' => 'https://attacker.example']);
    $this->assertFalse($foreign['reached'], 'A request from another site reached MCP Server.');
    $this->assertSame(403, $foreign['status']);
    $this->assertFalse($this->post('', 'GET', ['Origin' => 'https://attacker.example'])['reached']);
    $this->assertTrue($this->post($list, 'POST', ['Origin' => 'http://localhost'])['reached']);
    // The same host on another port is another site, and a browser sends
    // this site's cookies to it too: a page there is not this one (local
    // security review, 2026-11-28). The scheme is not compared: behind a
    // TLS proxy Drupal may see http where the browser sent https.
    $this->assertFalse($this->post($list, 'POST', ['Origin' => 'http://localhost:9999'])['reached'], 'Another port of this host was taken for this site.');
    $this->assertTrue($this->post($list, 'POST', ['Origin' => 'HTTP://LocalHost:80'])['reached'], 'This site, written another way, was refused.');
    $this->assertTrue($this->post($list)['reached']);
  }

  /**
   * Two calls with one ID in a POST each get their audit line.
   *
   * And 1 is not "1": JSON-RPC keeps them apart, so this does too.
   */
  public function testCallsThatShareAnId(): void {
    foreach ([5, 5, '5'] as $id) {
      $this->assertTrue($this->post($this->call('foreign_test_write', $id))['reached']);
    }

    $this->ended('foreign_test_write', 5, FALSE);
    $this->ended('foreign_test_write', 5, TRUE);
    $this->ended('foreign_test_write', '5', FALSE);
    $this->assertCount(3, $this->auditLines());

    // There is nothing left to mistake a later answer for.
    $this->ended('foreign_test_write', 5, FALSE);
    $this->ended('foreign_test_write', '5', FALSE);
    $this->assertCount(3, $this->auditLines());
  }

  /**
   * What the MCP SDK does not take for a request is not counted.
   */
  public function testWhatWouldNotRunIsNotCounted(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 1)
      ->save();
    $name = $this->wireName('foreign_test_write');

    foreach ([1.5, TRUE, NULL, ['x']] as $id) {
      $this->assertTrue($this->post(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $name]])['reached']);
    }
    // An answer that happens to carry a method, and a name that is no name.
    $this->assertTrue($this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'result' => [], 'params' => ['name' => $name]])['reached']);
    $this->assertTrue($this->post(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => [$name]]])['reached']);

    // None of them used the one write up.
    $this->assertTrue($this->post($this->call('foreign_test_write', 3))['reached']);
    $this->assertFalse($this->post($this->call('foreign_test_write', 4))['reached']);
  }

  /**
   * Several messages in one POST are refused, and none of them runs.
   *
   * MCP SDK 0.9 runs them one after the other in one request: a cache clear
   * among them rebuilds the container, and the call after it ran with all
   * its user may do, not with what the token allows.
   */
  public function testABatchIsRefused(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 1)
      ->save();

    $batches = [
      'two reads' => [$this->call('foreign_test_read', 1), $this->call('foreign_test_read', 2)],
      'one call' => [$this->call('foreign_test_read', 1)],
      'two writes, a list and a notification' => [
        $this->call('foreign_test_write', 'a'),
        $this->call('foreign_test_write', 'b'),
        ['jsonrpc' => '2.0', 'id' => 'c', 'method' => 'tools/list'],
        ['jsonrpc' => '2.0', 'method' => 'notifications/progress'],
      ],
    ];
    foreach ($batches as $what => $batch) {
      $answer = $this->post($batch);
      $this->assertFalse($answer['reached'], "MCP Server got a batch: $what.");
      $this->assertSame(400, $answer['status'], $what);
      $this->assertSame(-32600, $answer['body']['error']['code'] ?? NULL, $what);
    }
    $this->assertCount(0, $this->auditLines());

    // Nothing of it was counted: the one write of this minute is there.
    $this->assertTrue($this->post($this->call('foreign_test_write', 'd'))['reached']);
    $this->assertFalse($this->post($this->call('foreign_test_write', 'e'))['reached']);
  }

  /**
   * A tool MCP Server offers under another name is judged by that name.
   *
   * MCP Server 2.0.0-beta9 and later lets a ToolBuildEvent subscriber rename
   * a tool. The plugin ID then named nothing, and the call ran unjudged.
   */
  public function testARenamedToolIsJudged(): void {
    $manager = $this->container->get('plugin.manager.mcp_server.tool');
    if (!method_exists($manager, 'getDefinitionByPublicName')) {
      $this->markTestSkipped('This MCP Server cannot rename a tool.');
    }
    $plugin = $this->wireName('foreign_test_write');
    $this->container->get('event_dispatcher')->addListener('Drupal\mcp_server\Event\ToolBuildEvent', static function (object $event) use ($plugin): void {
      if ($event->getPublicName() === $plugin) {
        $event->setPublicName('renamed_write');
      }
    });
    $manager->clearCachedDefinitions();
    $this->assertNotNull($manager->getDefinitionByPublicName('renamed_write'), 'The tool was not renamed.');
    $this->config('mcp_tools.settings')->set('access.read_only_mode', TRUE)->save();

    $answer = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'renamed_write', 'arguments' => []]]);
    $this->assertFalse($answer['reached'], 'A write under its new name passed read-only mode.');
  }

  /**
   * The installed MCP SDK's class of an event.
   *
   * Mcp\Event up to mcp/sdk 0.9, Mcp\Server\Event from 0.10, which MCP
   * Server 2.0.0-beta8 and its bridge's 1.0.0-beta6 ask for.
   *
   * @return class-string
   *   The class name.
   */
  private static function sdkEvent(string $name): string {
    foreach (["Mcp\\Server\\Event\\$name", "Mcp\\Event\\$name"] as $class) {
      if (class_exists($class)) {
        return $class;
      }
    }
    throw new \LogicException("mcp/sdk has no $name event");
  }

}
