<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_policy\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\workspaces\Entity\Workspace;
use Mcp\Server\ClientGateway;
use GuzzleHttp\Psr7\Response as HttpResponse;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * A call MCP Tools lets in on MCP Server's endpoint runs in the stage.
 *
 * With mcp_tools_workspaces naming a workspace, every call is to run in it,
 * from any way in. On MCP Server's endpoint the middleware only let a call
 * in, and MCP Server's bridge then ran the tool itself, in Live: a site
 * that relied on the workspace for a person's review had writes go live
 * there with no word (local security review, 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class StagedOnMcpServerKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'dblog', 'update', 'serialization', 'workspaces', 'tool', 'mcp_tools', 'mcp_server',
    'mcp_server_tool_bridge', 'foreign_tool_test', 'mcp_tools_policy', 'mcp_tools_workspaces',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists('Drupal\\mcp_server\\McpServerFactory') || !class_exists('Drupal\\mcp_server_tool_bridge\\Entity\\McpToolConfig')) {
      $this->markTestSkipped('Needs MCP Server and MCP Server Tool Bridge on the site.');
    }
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('workspace');
    $this->container->get('module_handler')->loadInclude('workspaces', 'install');
    $this->installSchema('workspaces', array_keys(workspaces_schema()));
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools', 'mcp_tools_workspaces']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.default_scopes', ['read', 'write'])
      ->save();
    $this->container->get('entity_type.manager')->getStorage('mcp_tool_config')
      ->create(['id' => 'foreign_test_write', 'tool_id' => 'foreign_test_write', 'status' => TRUE])->save();
    $this->container->get('plugin.manager.mcp_server.tool')->clearCachedDefinitions();
    Workspace::create(['id' => 'ai', 'label' => 'AI'])->save();
    $this->config('mcp_tools_workspaces.settings')->set('workspace', 'ai')->save();
  }

  /**
   * The workspace MCP Server's handler ran in, for one POST.
   */
  private function workspaceOfThePost(array $message): ?string {
    $seen = 'not reached';
    $handler = new class($seen) implements RequestHandlerInterface {

      public function __construct(private ?string &$seen) {}

      public function handle(ServerRequestInterface $request): ResponseInterface {
        // Where MCP Server's bridge would run the tool.
        $manager = \Drupal::service('workspaces.manager');
        $this->seen = $manager->hasActiveWorkspace() ? (string) $manager->getActiveWorkspace()->id() : NULL;
        return new HttpResponse(202);
      }

    };
    $this->container->get('mcp_tools_policy.mcp_server')
      ->process(new ServerRequest('POST', 'http://localhost/mcp', ['Content-Type' => 'application/json'], (string) json_encode($message)), $handler);
    return $seen;
  }

  /**
   * A tool call runs in the workspace; what is no call is left alone.
   */
  public function testACallRunsInTheWorkspace(): void {
    $name = NULL;
    foreach ($this->container->get('plugin.manager.mcp_server.tool')->getDefinitions() as $wire => $definition) {
      if (($definition->toolId ?? NULL) === 'foreign_test_write') {
        $name = (string) $wire;
      }
    }
    $this->assertNotNull($name, 'MCP Server does not offer the test tool.');
    $this->assertSame('ai', $this->workspaceOfThePost([
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'tools/call',
      'params' => ['name' => $name, 'arguments' => ['value' => 'x']],
    ]), 'A call let in on MCP Server\'s endpoint ran outside the workspace.');
    $this->assertNull($this->workspaceOfThePost(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']));
  }

  /**
   * The gateway's run of a read in the workspace says no change was made.
   *
   * The note that a change waits in the workspace is the tool's that was
   * run: run adds none of its own, so a read gets none and a write one.
   */
  public function testTheGatewaysRunAddsNoWorkspaceNote(): void {
    $this->container->get('entity_type.manager')->getStorage('mcp_tool_config')
      ->create(['id' => 'mcp_gateway_run', 'tool_id' => 'mcp_gateway_run', 'status' => TRUE])->save();
    $tools = $this->container->get('plugin.manager.mcp_server.tool');
    $tools->clearCachedDefinitions();
    $this->container->get('workspaces.manager')->setActiveWorkspace(Workspace::load('ai'));
    $result = $tools->createInstance('tool_api__mcp_gateway_run')->execute(['tool_name' => 'mcp_tools_get_site_status'], $this->createStub(ClientGateway::class));
    $said = json_encode($result);
    $this->assertFalse($result->isError, $said);
    $this->assertStringNotContainsString('This change is in the workspace', $said);
  }

}
