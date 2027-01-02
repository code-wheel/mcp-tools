<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_approval\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_server_tool_bridge\McpServerToolBridgeInvoker;
use Drupal\mcp_tools_approval\Form\DecideApprovalForm;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use GuzzleHttp\Psr7\Response as HttpResponse;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * An approved call through MCP Server, with mcp_tools_policy's door.
 *
 * The door checks every call of a POST before MCP Server runs any; the MCP
 * SDK then handles each in a fiber of its own, and the bridge runs the tool
 * through Tool API's runner. Here that last part is a stand-in that does
 * the same, so the approval has to get from the door to the tool across
 * the fiber, and a POST the door refuses has to give it back.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_approval')]
final class McpServerApprovalKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'dblog',
    'update',
    'serialization',
    'tool',
    'mcp_tools',
    'mcp_tools_structure',
    'mcp_server',
    'mcp_server_tool_bridge',
    'mcp_tools_policy',
    'mcp_tools_approval',
  ];

  /**
   * A person who may approve.
   */
  private UserInterface $approver;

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
    $this->installSchema('mcp_tools_approval', ['mcp_tools_approval']);
    $this->installConfig(['mcp_tools']);
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    Role::create(['id' => 'other', 'label' => 'Other'])->save();
    $this->createUser();
    $this->approver = $this->createUser(['approve mcp tool calls']);
    $this->setUpCurrentUser([], ['mcp_tools use structure', 'administer permissions']);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.default_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->set('access.confirm_destructive_tools', TRUE)
      ->save();
    $this->container->get('entity_type.manager')->getStorage('mcp_tool_config')
      ->create(['id' => 'mcp_structure_delete_role', 'tool_id' => 'mcp_structure_delete_role', 'status' => TRUE])->save();
    $this->container->get('plugin.manager.mcp_server.tool')->clearCachedDefinitions();
  }

  /**
   * A tools/call message for deleting a role.
   */
  private function deleteRole(int $id, string $role): array {
    foreach ($this->container->get('plugin.manager.mcp_server.tool')->getDefinitions() as $name => $definition) {
      if (($definition->toolId ?? NULL) === 'mcp_structure_delete_role') {
        return ['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => ['id' => $role]]];
      }
    }
    $this->fail('MCP Server does not offer mcp_structure_delete_role.');
  }

  /**
   * Sends one POST through the door; what it lets in runs as MCP Server would.
   *
   * @return array<int, array{ran: bool, text: string}>
   *   Per request ID: whether its tool ran and succeeded, and what it said.
   */
  private function post(array ...$messages): array {
    $handler = new class($this->container->get('tool.runner'), $this->container->get('plugin.manager.mcp_server.tool'), $this->container->get('mcp_tools.tool_call_context')) implements RequestHandlerInterface {

      public function __construct(private object $runner, private object $mcpTools, private object $context) {}

      /**
       * {@inheritdoc}
       */
      public function handle(ServerRequestInterface $request): ResponseInterface {
        // The door holds what it let in, and is no call of its own: each
        // tool is a call, with its own correlation ID and undo entry.
        if ($this->context->isActive()) {
          throw new \LogicException('The door made one call of the whole POST.');
        }
        $decoded = json_decode((string) $request->getBody(), TRUE);
        $answers = [];
        foreach (array_is_list($decoded) ? $decoded : [$decoded] as $message) {
          $toolId = $this->mcpTools->getDefinition($message['params']['name'])->toolId;
          // The MCP SDK handles each request in a fiber of its own, and the
          // bridge hands the arguments to Tool API's runner as they came.
          $fiber = new \Fiber(fn() => $this->runner->run($toolId, $message['params']['arguments'], invoker: McpServerToolBridgeInvoker::create()));
          $fiber->start();
          // Core yields inside a fiber (the renderer, the theme registry)
          // and wants to be resumed at once.
          while (!$fiber->isTerminated()) {
            $fiber->resume();
          }
          $invocation = $fiber->getReturn();
          $answers[] = [
            'id' => $message['id'],
            'ran' => $invocation->hasExecuted() && $invocation->getResult()->isSuccess(),
            'text' => (string) $invocation->getResult()->getMessage(),
          ];
        }
        return new HttpResponse(200, ['Content-Type' => 'application/json'], (string) json_encode($answers));
      }

    };
    $body = count($messages) === 1 ? $messages[0] : $messages;
    $response = $this->container->get('mcp_tools_policy.mcp_server')
      ->process(new ServerRequest('POST', 'http://localhost/mcp', ['Content-Type' => 'application/json'], (string) json_encode($body)), $handler);
    $decoded = json_decode((string) $response->getBody(), TRUE);
    $answers = [];
    foreach (array_is_list($decoded) ? $decoded : [$decoded] as $answer) {
      // The door's own answer is JSON-RPC: a refusal, or an error, which has
      // no ID when several messages came at once.
      $answers[(string) $answer['id']] = isset($answer['jsonrpc'])
        ? ['ran' => FALSE, 'text' => (string) json_encode($answer['result'] ?? $answer['error'])]
        : ['ran' => $answer['ran'], 'text' => $answer['text']];
    }
    return $answers;
  }

  /**
   * Whether the role is there, read from storage.
   */
  private function exists(string $role): bool {
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    return Role::load($role) !== NULL;
  }

  /**
   * The request's status.
   */
  private function statusOf(int $id): ?string {
    return $this->container->get('mcp_tools_approval.gate')->load($id)['status'] ?? NULL;
  }

  /**
   * A person approves on the admin form.
   */
  private function approve(int $id): void {
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->approver);
    $state = (new FormState())->addBuildInfo('args', [(string) $id, 'approve']);
    $this->container->get('form_builder')->submitForm(DecideApprovalForm::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->setCurrentUser($current);
  }

  /**
   * An approved call runs once, in the fiber MCP Server runs it in.
   */
  public function testAnApprovedCallRunsOnce(): void {
    $answers = $this->post($this->deleteRole(1, 'builder'));
    $this->assertFalse($answers[1]['ran']);
    $this->assertStringContainsString('approval request #1', $answers[1]['text']);
    $this->approve(1);

    $answers = $this->post($this->deleteRole(2, 'builder'));
    $this->assertTrue($answers[2]['ran'], 'The tool refused the call the door let in: ' . $answers[2]['text']);
    $this->assertFalse($this->exists('builder'));
    $this->assertSame('used', $this->statusOf(1));
    $this->assertNull($this->statusOf(2), 'The tool opened a second request for the call the door let in.');
  }

  /**
   * Two approved calls in one POST are refused, and keep their approvals.
   *
   * Sent one by one, each runs on its own.
   */
  public function testTwoApprovedCallsInOnePost(): void {
    $this->post($this->deleteRole(1, 'builder'));
    $this->post($this->deleteRole(2, 'other'));
    $this->assertSame('pending', $this->statusOf(1));
    $this->assertSame('pending', $this->statusOf(2));
    $this->approve(1);
    $this->approve(2);

    $answers = $this->post($this->deleteRole(3, 'builder'), $this->deleteRole(4, 'other'));
    $this->assertSame([''], array_keys($answers), 'A batch has one answer, with no ID.');
    $this->assertStringContainsString('batching is not supported', $answers['']['text']);
    $this->assertTrue($this->exists('builder'));
    $this->assertTrue($this->exists('other'));
    $this->assertSame('approved', $this->statusOf(1), 'A call that never ran spent its approval.');
    $this->assertSame('approved', $this->statusOf(2), 'A call that never ran spent its approval.');

    $answers = $this->post($this->deleteRole(5, 'builder'));
    $this->assertTrue($answers[5]['ran'], $answers[5]['text']);
    $answers = $this->post($this->deleteRole(6, 'other'));
    $this->assertTrue($answers[6]['ran'], 'The second call lost its approval to the first: ' . $answers[6]['text']);
    $this->assertFalse($this->exists('builder'));
    $this->assertFalse($this->exists('other'));
    $this->assertNull($this->statusOf(3));
  }

  /**
   * A POST the door refuses runs nothing, and leaves the approval there.
   */
  public function testARefusedPostGivesTheApprovalBack(): void {
    $this->post($this->deleteRole(1, 'builder'));
    $this->approve(1);

    // Sent with a call nobody approved: the door refuses the whole POST, and
    // asks nobody about either.
    $answers = $this->post($this->deleteRole(2, 'builder'), $this->deleteRole(3, 'other'));
    $this->assertSame([''], array_keys($answers), 'A batch has one answer, with no ID.');
    $this->assertFalse($answers['']['ran']);
    $this->assertNull($this->statusOf(2), 'A batch opened an approval request.');
    $this->assertTrue($this->exists('builder'));
    $this->assertSame('approved', $this->statusOf(1), 'A call that never ran spent its approval.');

    $answers = $this->post($this->deleteRole(4, 'builder'));
    $this->assertTrue($answers[4]['ran'], $answers[4]['text']);
    $this->assertFalse($this->exists('builder'));
    $this->assertSame('used', $this->statusOf(1));
  }

  /**
   * A call the MCP SDK rejects did not run: its approval stands.
   */
  public function testACallTheSdkRejectsKeepsTheApproval(): void {
    $this->post($this->deleteRole(1, 'builder'));
    $this->approve(1);

    $message = $this->deleteRole(2, 'builder');
    $handler = new class($this->container->get('event_dispatcher'), $this->createStub(SessionInterface::class), self::errorEvent()) implements RequestHandlerInterface {

      public function __construct(private object $events, private SessionInterface $session, private string $errorEvent) {}

      /**
       * {@inheritdoc}
       */
      public function handle(ServerRequestInterface $request): ResponseInterface {
        $message = json_decode((string) $request->getBody(), TRUE);
        $call = (new CallToolRequest($message['params']['name'], $message['params']['arguments']))->withId($message['id']);
        $this->events->dispatch(new ($this->errorEvent)(Error::forInvalidParams('Invalid parameters', $message['id']), $call, $this->session, NULL));
        return new HttpResponse(200);
      }

    };
    $this->container->get('mcp_tools_policy.mcp_server')
      ->process(new ServerRequest('POST', 'http://localhost/mcp', ['Content-Type' => 'application/json'], (string) json_encode($message)), $handler);

    $this->assertTrue($this->exists('builder'));
    $this->assertSame('approved', $this->statusOf(1), 'A call that never ran spent its approval.');
  }

  /**
   * The installed MCP SDK's class of its error event.
   *
   * Mcp\Event up to mcp/sdk 0.9, Mcp\Server\Event from 0.10.
   *
   * @return class-string
   *   The class name.
   */
  private static function errorEvent(): string {
    foreach (['Mcp\Server\Event\ErrorEvent', 'Mcp\Event\ErrorEvent'] as $class) {
      if (class_exists($class)) {
        return $class;
      }
    }
    throw new \LogicException('mcp/sdk has no ErrorEvent');
  }

}
