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
 * Another module's tool returns an entity, and a later call gives it back.
 *
 * Tool Belt's tools pass entities from call to call: one loads an entity,
 * the next reads its fields or saves it. Over MCP an entity is a handle,
 * a text Tool API keeps for the user. The server told clients to "pass an
 * ID or a handle token", gave no handle (an entity came back as its PHP
 * class name) and took none ("This input must be an entity"): about a
 * third of Tool Belt's tools could not be used through it (found
 * 2026-11-28 with Tool Belt 1.0.0-alpha7 behind the server).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class EntityHandlesKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'foreign_tool_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser(['name' => 'the caller'], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
  }

  /**
   * Calls a tool through the handler, as the server builds it.
   */
  private function call(string $tool, array $arguments): CallToolResult {
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      TRUE,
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
   * An entity comes back as a handle, and the handle is taken as the entity.
   */
  public function testAnEntityGoesFromOneCallToTheNext(): void {
    $uid = (string) $this->container->get('current_user')->id();
    $loaded = $this->call('foreign_test_load_user', ['uid' => $uid]);
    $this->assertFalse($loaded->isError, (string) $loaded->content[0]->text);
    $handle = $loaded->structuredContent['data']['account'] ?? NULL;
    $this->assertIsString($handle);
    $this->assertStringStartsWith('handle:', $handle, 'The entity did not come back as a handle: ' . $handle);
    // The text says what the handle stands for, and what to do with it.
    $text = (string) $loaded->content[0]->text;
    $this->assertStringContainsString($handle, $text);
    $this->assertStringContainsString('type: user', $text);

    $named = $this->call('foreign_test_name_of', ['entity' => $handle]);
    $this->assertFalse($named->isError, 'The handle was not taken as the entity: ' . $named->content[0]->text);
    $this->assertSame('the caller', $named->structuredContent['data']['label']);

    // An optional entity left empty is not given, as models send it.
    foreach (['', NULL] as $empty) {
      $named = $this->call('foreign_test_name_of', ['entity' => $handle, 'also' => $empty]);
      $this->assertFalse($named->isError, 'An empty optional entity was refused: ' . $named->content[0]->text);
      $this->assertSame('the caller', $named->structuredContent['data']['label']);
    }
    $named = $this->call('foreign_test_name_of', ['entity' => $handle, 'also' => $handle]);
    $this->assertSame('the caller, the caller', $named->structuredContent['data']['label'] ?? NULL, (string) $named->content[0]->text);

    // A required one is not given by an empty text.
    $refused = $this->call('foreign_test_name_of', ['entity' => '']);
    $this->assertTrue($refused->isError, 'An empty text was taken for a required entity.');
  }

  /**
   * What is not a handle of this user is refused, with the way on.
   */
  public function testWhatIsNotAHandleIsRefused(): void {
    $byId = $this->call('foreign_test_name_of', ['entity' => '1']);
    $this->assertTrue($byId->isError);
    $this->assertStringContainsString('handle', (string) $byId->content[0]->text, 'The refusal does not say that a handle is needed.');

    $gone = $this->call('foreign_test_name_of', ['entity' => 'handle:00000000-0000-4000-8000-000000000000']);
    $this->assertTrue($gone->isError, 'A handle nobody gave was taken.');
    $this->assertStringContainsString('handle', (string) $gone->content[0]->text);
  }

  /**
   * The schema says what the server takes: a handle, and not an ID.
   */
  public function testTheSchemaSaysHandle(): void {
    $schema = (new ToolApiSchemaConverter())->toolDefinitionToInputSchema($this->container->get('plugin.manager.tool')->getDefinition('foreign_test_name_of'));
    $this->assertSame('string', $schema['properties']['entity']['type']);
    $this->assertStringContainsString('handle', $schema['properties']['entity']['description']);
    $this->assertStringNotContainsString('an ID', $schema['properties']['entity']['description'], 'The schema still says an ID is taken.');

    // What goes out is a text, and a client checks the answer against the
    // output schema: it must not ask for anything else there.
    $output = (new ToolApiSchemaConverter())->toolDefinitionToOutputSchema($this->container->get('plugin.manager.tool')->getDefinition('foreign_test_load_user'));
    $account = $output['properties']['data']['properties']['account'];
    $this->assertTrue(!isset($account['type']) || in_array('string', (array) $account['type'], TRUE), (string) json_encode($account));
  }

}
