<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy;

use CodeWheel\McpSecurity\Validation\OriginValidator;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_tools\Policy\CallStageInterface;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\SameOrigin;
use Drupal\mcp_tools\Policy\ToolPolicy;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\tool\Tool\ToolDefinition;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * The rules of MCP Tools in front of MCP Server's HTTP endpoint.
 *
 * MCP Server runs Tool API tools through its tool bridge. Its own rule is
 * the permission of the acting user. This adds, for a tool of any module
 * that is called there: this site's scopes, read-only mode and config-only
 * mode, the write limits, and an audit line.
 *
 * It sits where MCP Server asks for such rules: a PSR-15 middleware tagged
 * mcp_server.transport_middleware, which runs before the MCP SDK sees the
 * request. A call that is refused never reaches MCP Server. It is answered
 * here with a tool result that says why, which a model can read. How a
 * call that was let in has ended comes from the SDK's own events.
 *
 * What it cannot do:
 * - MCP Server over STDIO (drush) has no HTTP stack, so no rule holds
 *   there.
 * - It cannot see whether a call that came back as an error had run. Such
 *   a call keeps its count against the limit and gets an audit line that
 *   says "failed". MCP Tools' own server knows, and gives the count back.
 */
final class McpServerPolicy implements MiddlewareInterface, EventSubscriberInterface {

  /**
   * Calls that were let in, by JSON-RPC ID, until their outcome is known.
   *
   * @var array<string, list<array{0: \Drupal\tool\Tool\ToolDefinition, 1: array<string, mixed>}>>
   */
  private array $pending = [];

  public function __construct(
    private readonly ToolPolicy $policy,
    private readonly PluginManagerInterface $mcpServerTools,
    private readonly PluginManagerInterface $tools,
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
    private readonly ?CallStageInterface $stage = NULL,
    private readonly ?McpToolCallContext $callContext = NULL,
  ) {}

  /**
   * {@inheritdoc}
   *
   * The MCP SDK's events are in Mcp\Event up to mcp/sdk 0.9 and in
   * Mcp\Server\Event from 0.10, which MCP Server 2.0.0-beta8 and its
   * bridge's 1.0.0-beta6 ask for. The dispatcher names an event by its
   * class: listening under the 0.9 names only, no call through MCP Server
   * on 0.10 had its audit line, and no count was given back (the Drupal 12
   * trial, 2026-12-13). Both names are listened to; a site has one SDK.
   */
  public static function getSubscribedEvents(): array {
    return [
      'Mcp\Server\Event\ResponseEvent' => 'onResponse',
      'Mcp\Event\ResponseEvent' => 'onResponse',
      'Mcp\Server\Event\ErrorEvent' => 'onError',
      'Mcp\Event\ErrorEvent' => 'onError',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
    // A browser page of another site sends its Origin. MCP Server took one
    // with a valid session cookie (seen on its beta7); the MCP
    // specification has a server check it, and MCP Tools' own endpoint
    // does. A page on another port of this host is another site.
    // Clients that are not browsers send none. Against DNS rebinding this
    // does not help (the Origin then names the attacker's host, and so does
    // the Host header): Drupal's trusted_host_patterns does.
    $origin = trim($request->getHeaderLine('Origin'));
    $hostHeader = $request->getHeaderLine('Host') ?: $request->getUri()->getAuthority();
    if ($origin !== '' && !$this->originAllowed($origin, $hostHeader)) {
      return new Response(403, ['Content-Type' => 'text/plain'], 'Forbidden: a request from another site (its Origin) is not taken here.');
    }
    if (strtoupper($request->getMethod()) !== 'POST') {
      return $handler->handle($request);
    }
    // MCP Server reads the body after this, so it gets a fresh one.
    $body = (string) $request->getBody();
    $request = $request->withBody(Utils::streamFor($body));
    $decoded = json_decode($body, TRUE);
    if (!is_array($decoded)) {
      return $handler->handle($request);
    }
    $batch = array_is_list($decoded);
    $messages = $batch ? $decoded : [$decoded];

    // A call a person approved in Drupal is let in here, and its tool runs
    // later, in a fiber the MCP SDK starts: the approval waits for it until
    // the POST is done. Not a call context: each tool is still a call of
    // its own.
    $this->callContext?->openDoor();
    try {
      return $this->judge($messages, $batch, $request, $handler);
    }
    finally {
      $this->callContext?->closeDoor();
    }
  }

  /**
   * Judges each message of the POST, and has MCP Server run it or not.
   */
  private function judge(array $messages, bool $batch, ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
    // One entry per message of the POST, in its order: NULL for what is not
    // judged here, the refusal, or the tool and its arguments.
    $verdicts = [];
    $anyRefused = FALSE;
    foreach ($messages as $at => $message) {
      $verdicts[$at] = NULL;
      $definition = self::isRequest($message) && $message['method'] === 'tools/call'
        ? $this->toolBehind($message['params']['name'] ?? NULL)
        : NULL;
      if ($definition === NULL) {
        continue;
      }
      $arguments = $message['params']['arguments'] ?? [];
      $arguments = is_array($arguments) ? $arguments : [];
      $refusal = $this->policy->admit($definition, $arguments);
      if ($refusal !== NULL) {
        $verdicts[$at] = $refusal;
        $anyRefused = TRUE;
        continue;
      }
      $verdicts[$at] = [$definition, $arguments];
    }

    if (!$anyRefused) {
      $admitted = FALSE;
      foreach ($verdicts as $at => $verdict) {
        if (is_array($verdict)) {
          $this->pending[self::key($messages[$at]['id'])][] = $verdict;
          $admitted = TRUE;
        }
      }
      // MCP Server's bridge runs the tools it was let call while this
      // handles the request, each at once through Tool API's runner. Where
      // the site stages calls (mcp_tools_workspaces), that is in the stage,
      // as on every other way in: here they went to Live.
      if ($admitted && $this->stage !== NULL) {
        return $this->stage->run(static fn(): ResponseInterface => $handler->handle($request));
      }
      return $handler->handle($request);
    }

    // MCP Server would run the rest of the POST, and part of a POST cannot
    // be answered from here. So none of it runs: every request in it gets
    // an answer, and what was counted for the others is given back.
    $answers = [];
    foreach ($messages as $at => $message) {
      $verdict = $verdicts[$at];
      if (is_array($verdict)) {
        $this->policy->giveBack($verdict[0], $verdict[1]);
      }
      if (!self::isRequest($message)) {
        continue;
      }
      $answers[] = $verdict instanceof ToolRefusal
        ? self::refusalResult($message['id'], $verdict)
        : [
          'jsonrpc' => '2.0',
          'id' => $message['id'],
          'error' => ['code' => -32000, 'message' => 'Not run: it was sent together with a tool call that was refused.'],
        ];
    }
    return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($batch ? $answers : $answers[0]));
  }

  /**
   * Whether an Origin may call: this site itself, or a listed host.
   *
   * This site is its host and port, as the browser sent them (SameOrigin).
   * The list is MCP Tools' own (mcp_tools_remote allowed_origins), of
   * hosts, so one list serves both endpoints.
   */
  private function originAllowed(string $origin, string $hostHeader): bool {
    $originHost = (string) parse_url($origin, PHP_URL_HOST);
    if ($originHost === '') {
      return FALSE;
    }
    if (SameOrigin::is($origin, $hostHeader)) {
      return TRUE;
    }
    $listed = array_values(array_filter(array_map('trim', (array) ($this->configFactory?->get('mcp_tools_remote.settings')->get('allowed_origins') ?? []))));
    return $listed !== [] && (new OriginValidator($listed))->isAllowed($originHost);
  }

  /**
   * Whether a message is one the MCP SDK takes for a request.
   *
   * The same reading as the SDK's: a message with an error or a result is
   * an answer, and a request has a method and an ID that is a string or an
   * integer. Anything else is not run there, so it is not judged here.
   */
  private static function isRequest(mixed $message): bool {
    return is_array($message)
      && !isset($message['error'])
      && !isset($message['result'])
      && isset($message['method'], $message['id'])
      && is_string($message['method'])
      && (is_string($message['id']) || is_int($message['id']));
  }

  /**
   * A key for a JSON-RPC ID that keeps 1 and "1" apart, as JSON-RPC does.
   */
  private static function key(int|string $id): string {
    return (is_int($id) ? 'i' : 's') . $id;
  }

  /**
   * A call that was let in has an answer: its audit line.
   *
   * @param object $event
   *   The SDK's ResponseEvent: Mcp\Server\Event\ResponseEvent (mcp/sdk 0.10)
   *   or Mcp\Event\ResponseEvent (0.9 and before), alike in what is read.
   */
  public function onResponse(object $event): void {
    $call = $this->take($event->getRequest());
    if ($call === NULL) {
      return;
    }
    $result = $event->getResponse()->result;
    $failed = is_object($result) ? (bool) ($result->isError ?? FALSE) : (is_array($result) && !empty($result['isError']));
    $this->policy->record($call[0], $call[1], !$failed);
  }

  /**
   * A call that was let in ended in a protocol error.
   *
   * The SDK says "invalid params" for an unknown tool or arguments that do
   * not fit, before the tool runs: that call did not run, and its count
   * goes back. Any other error came while the tool ran or after: it ran,
   * as far as anyone can tell. Its count stays and its line says it
   * failed: every error gave the count back and left no line, a write
   * that threw halfway among them (audit of 1.0.0-beta43).
   *
   * @param object $event
   *   The SDK's ErrorEvent: Mcp\Server\Event\ErrorEvent (mcp/sdk 0.10) or
   *   Mcp\Event\ErrorEvent (0.9 and before), alike in what is read.
   */
  public function onError(object $event): void {
    $call = $this->take($event->getRequest());
    if ($call === NULL) {
      return;
    }
    $notRun = [Error::PARSE_ERROR, Error::INVALID_REQUEST, Error::METHOD_NOT_FOUND, Error::INVALID_PARAMS];
    if (in_array($event->getError()->code, $notRun, TRUE)) {
      $this->policy->giveBack($call[0]);
      return;
    }
    $this->policy->record($call[0], $call[1], FALSE);
  }

  /**
   * Takes a call off the list of those that were let in.
   *
   * @return array{0: \Drupal\tool\Tool\ToolDefinition, 1: array<string, mixed>}|null
   *   The tool and its arguments, or NULL for a request this did not let in.
   */
  private function take(Request $request): ?array {
    $key = self::key($request->getId());
    if (empty($this->pending[$key])) {
      return NULL;
    }
    // A list, in the order the calls came in: a POST may use one ID twice.
    $call = array_shift($this->pending[$key]);
    if ($this->pending[$key] === []) {
      unset($this->pending[$key]);
    }
    return $call;
  }

  /**
   * The Tool API tool behind a name MCP Server offers, if there is one.
   *
   * MCP Server also has tools of its own that are no Tool API tools. Those
   * are not judged here.
   */
  private function toolBehind(mixed $name): ?ToolDefinition {
    if (!is_string($name) || $name === '') {
      return NULL;
    }
    $offered = $this->mcpServerTools->getDefinition($name, FALSE);
    $toolId = is_object($offered) ? ($offered->toolId ?? NULL) : NULL;
    if (!is_string($toolId) || $toolId === '') {
      return NULL;
    }
    // The bridge stores ":" in a Tool API ID as "___".
    $definition = $this->tools->getDefinition(str_replace('___', ':', $toolId), FALSE);
    return $definition instanceof ToolDefinition ? $definition : NULL;
  }

  /**
   * A refusal as a tool result: text the client's model can read.
   *
   * No structured content: a client checks that against the tool's output
   * schema, which a refusal does not follow.
   *
   * @return array<string, mixed>
   *   The JSON-RPC response.
   */
  private static function refusalResult(int|string $id, ToolRefusal $refusal): array {
    return [
      'jsonrpc' => '2.0',
      'id' => $id,
      'result' => [
        'content' => [['type' => 'text', 'text' => $refusal->message]],
        'isError' => TRUE,
      ],
    ];
  }

}
