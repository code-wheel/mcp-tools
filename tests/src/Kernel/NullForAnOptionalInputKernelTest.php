<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;

/**
 * A null for an optional input means it was not given.
 *
 * Clients written in typed languages send every field of a call, with
 * null for the ones left out, and models do it too. The server refused
 * such a call: "limit: The data (null) must match the type: integer".
 * Tool API's own schema takes null for an optional input (found
 * 2026-11-28, measuring its schema against ours). A null for a required
 * input is still refused.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class NullForAnOptionalInputKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
  }

  /**
   * Calls a tool through the handler, as the server builds it.
   */
  private function call(string $tool, array $arguments): CallToolResult {
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      FALSE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      $this->container->get('event_dispatcher'),
      NULL,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnArgument(1);
    $response = $handler->handle((new CallToolRequest($tool, $arguments))->withId(7), $session);
    $this->assertInstanceOf(Response::class, $response);
    return $response->result;
  }

  /**
   * The optional input left out, and the same input given as null.
   */
  public function testANullForAnOptionalInputIsNotGiven(): void {
    $without = $this->call('mcp_tools_list_config', []);
    $this->assertFalse($without->isError, (string) $without->content[0]->text);

    $withNull = $this->call('mcp_tools_list_config', ['prefix' => NULL]);
    $this->assertFalse($withNull->isError, 'A null for an optional input was refused: ' . $withNull->content[0]->text);
    $this->assertSame($without->structuredContent['data'], $withNull->structuredContent['data']);

    // A value is still a value.
    $filtered = $this->call('mcp_tools_list_config', ['prefix' => 'system.']);
    $this->assertFalse($filtered->isError);
    $this->assertNotSame($without->structuredContent['data'], $filtered->structuredContent['data']);
  }

  /**
   * A required input is not given by a null.
   */
  public function testANullForARequiredInputIsRefused(): void {
    $result = $this->call('mcp_tools_get_config', ['name' => NULL]);
    $this->assertTrue($result->isError, 'A null was taken for a required input.');
    $this->assertStringContainsString('name', (string) $result->content[0]->text);
  }

}
