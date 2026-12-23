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
      // The door's own answer is JSON-RPC: a refusal, or "not run".
      $answers[$answer['id']] = isset($answer['jsonrpc'])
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
   * Two approved calls in one POST both run, each on its own approval.
   */
  public function testTwoApprovedCallsInOnePost(): void {
    $this->post($this->deleteRole(1, 'builder'), $this->deleteRole(2, 'other'));
    $this->assertSame('pending', $this->statusOf(1));
    $this->assertSame('pending', $this->statusOf(2));
    $this->approve(1);
    $this->approve(2);

    $answers = $this->post($this->deleteRole(3, 'builder'), $this->deleteRole(4, 'other'));
    $this->assertTrue($answers[3]['ran'], $answers[3]['text']);
    $this->assertTrue($answers[4]['ran'], 'The second call of the POST lost its approval to the first: ' . $answers[4]['text']);
    $this->assertFalse($this->exists('builder'));
    $this->assertFalse($this->exists('other'));
    $this->assertNull($this->statusOf(3));
  }

  /**
   * A POST the door refuses runs nothing, and gives the approval back.
   */
  public function testARefusedPostGivesTheApprovalBack(): void {
    $this->post($this->deleteRole(1, 'builder'));
    $this->approve(1);

    // Sent with a call nobody approved: the door refuses the whole POST.
    $answers = $this->post($this->deleteRole(2, 'builder'), $this->deleteRole(3, 'other'));
    $this->assertFalse($answers[2]['ran']);
    $this->assertFalse($answers[3]['ran']);
    $this->assertStringContainsString('approval request #2', $answers[3]['text']);
    $this->assertTrue($this->exists('builder'));
    $this->assertSame('approved', $this->statusOf(1), 'A call that never ran spent its approval.');

    $answers = $this->post($this->deleteRole(4, 'builder'));
    $this->assertTrue($answers[4]['ran'], $answers[4]['text']);
    $this->assertFalse($this->exists('builder'));
    $this->assertSame('used', $this->statusOf(1));
  }

}
