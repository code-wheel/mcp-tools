<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_policy\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiGateway;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_server_tool_bridge\McpServerToolBridgeInvoker;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\Invoker;
use Mcp\Capability\Discovery\SchemaValidator as SdkBeforeTenSchemaValidator;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\ClientGateway;
use Psr\Log\NullLogger;

/**
 * The gateway's find, describe and run, as Tool API tools for MCP Server.
 *
 * A site on MCP Server maps tools one by one into its Tool Bridge, and a
 * client pays some 300 tokens a tool on every connection. With these three
 * mapped it reaches every tool, as an MCP client of MCP Tools' own server
 * in gateway mode does. Run calls another tool, so that tool's rules hold:
 * its access, the scopes, the limits, the yes, the audit line.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class GatewayToolsKernelTest extends KernelTestBase {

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
    'mcp_tools_users',
    'image',
    'mcp_tools_image_styles',
    'mcp_tools_config',
    'mcp_server',
    'mcp_server_tool_bridge',
    'foreign_tool_test',
    'mcp_tools_policy',
  ];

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
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->set('access.confirm_destructive_tools', TRUE)
      ->save();
    // The first account is uid 1, which passes every permission check.
    $this->createUser();
    // The site status asks Drupal's permission for the page that shows it.
    $this->setUpCurrentUser([], ['mcp_tools use gateway', 'mcp_tools use site_health', 'mcp_tools use discovery', 'administer site configuration']);
  }

  /**
   * A call as MCP Server's bridge makes it: name => [success, text, data].
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Whether it worked, its message, and its data.
   */
  private function call(string $tool, array $input, array $scopes = ['read']): array {
    $this->container->get('mcp_tools.access_manager')->setScopes($scopes);
    $definition = $this->container->get('plugin.manager.tool')->getDefinition($tool);
    // The invoker Tool Bridge gives the tools it runs.
    $invoker = class_exists(McpServerToolBridgeInvoker::class) ? McpServerToolBridgeInvoker::create() : new Invoker('mcp_server');
    $outcome = $this->container->get('mcp_tools.tool_policy')->run($definition, $input, $invoker);
    if ($outcome instanceof ToolRefusal) {
      return [FALSE, $outcome->message, []];
    }
    $result = $outcome->getResult();
    return [$result->isSuccess(), (string) $result->getMessage(), $result->getContextValues()];
  }

  /**
   * Find, describe and run reach a tool, under the names the client sees.
   */
  public function testFindDescribeAndRunReachATool(): void {
    [$found, $text] = $this->call('mcp_gateway_find', ['query' => 'site status']);
    $this->assertTrue($found, $text);
    $this->assertStringContainsString('mcp_tools_get_site_status', $text);
    // The client knows the run tool as Tool Bridge serves it.
    $this->assertStringContainsString('tool_api__mcp_gateway_run', $text);
    $this->assertStringNotContainsString('mcp_tools_execute_tool', $text);

    [$described, $text] = $this->call('mcp_gateway_describe', ['tool_name' => 'mcp_tools_get_site_status']);
    $this->assertTrue($described, $text);
    $this->assertStringContainsString('mcp_tools_get_site_status', $text);

    [$ran, $text, $data] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => []]);
    $this->assertTrue($ran, $text);
    $this->assertArrayHasKey('drupal_version', $data['data'] ?? [], json_encode($data));

    // Arguments a model sent as JSON text are read; what is not an object
    // runs nothing, rather than the tool without the arguments it was given.
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => '{}']);
    $this->assertTrue($ran, $text);
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => 'type=article']);
    $this->assertFalse($ran, $text);
    $this->assertStringContainsString('object', $text);

    // Text that says nothing is no arguments.
    foreach (['null', '  '] as $nothing) {
      [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => $nothing]);
      $this->assertTrue($ran, $text);
    }

    // Run asks for no yes of its own, and runs a read in read-only mode.
    $this->config('mcp_tools.settings')->set('access.read_only_mode', TRUE)->save();
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status'], ['read', 'write']);
    $this->assertTrue($ran, $text);
    $this->config('mcp_tools.settings')->set('access.read_only_mode', FALSE)->save();

    // The gateway is no way round that permission.
    $this->setUpCurrentUser([], ['mcp_tools use gateway', 'mcp_tools use site_health', 'mcp_tools use discovery']);
    [, $text] = $this->call('mcp_gateway_find', ['query' => 'site status']);
    $this->assertStringNotContainsString('mcp_tools_get_site_status', $text);
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => []]);
    $this->assertFalse($ran, 'The gateway ran a read this user may not make.');
    $this->assertStringNotContainsString('drupal_version', $text);

    // A mapping under a name of its own: the texts use it.
    $this->container->get('entity_type.manager')->getStorage('mcp_tool_config')->create(['id' => 'run', 'tool_id' => 'mcp_gateway_run', 'status' => TRUE])->save();
    [, $text] = $this->call('mcp_gateway_find', ['query' => 'site status']);
    $this->assertStringContainsString('tool_api__run', $text);
  }

  /**
   * Whether an account of that name was made.
   */
  private function made(string $name): bool {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    return $storage->loadByProperties(['name' => $name]) !== [];
  }

  /**
   * The tool that is run keeps its rules: scope, the yes, the audit line.
   */
  public function testTheRulesOfTheToolThatIsRunHold(): void {
    $this->setUpCurrentUser([], ['mcp_tools use gateway'], TRUE);
    $create = static fn (string $name): array => ['tool_name' => 'mcp_create_user', 'arguments' => ['username' => $name, 'email' => "$name@example.com"]];

    // A read session runs no write tool.
    [$ran, $text] = $this->call('mcp_gateway_run', $create('reader'));
    $this->assertFalse($ran, $text);
    $this->assertFalse($this->made('reader'), 'A write ran in a read session.');

    // With the write scope it runs, as it would called by its own name.
    [$ran, $text] = $this->call('mcp_gateway_run', $create('writer'), ['read', 'write']);
    $this->assertTrue($ran, $text);
    $this->assertTrue($this->made('writer'));

    // A tool that says it is destructive, on a site that insists on a yes:
    // nobody is asked on MCP Server, so it does not run.
    $this->container->get('entity_type.manager')->getStorage('image_style')->create(['name' => 'kept', 'label' => 'Kept'])->save();
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_image_styles_delete', 'arguments' => ['style_id' => 'kept', 'force' => TRUE]], ['read', 'write']);
    $this->assertFalse($ran, $text);
    $this->assertStringContainsString('destructive', $text);
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('image_style')->loadUnchanged('kept'), 'A destructive tool ran without a yes.');

    // A tool that always asks, also where the site does not insist.
    $this->config('mcp_tools.settings')->set('access.confirm_destructive_tools', FALSE)->save();
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_config_enable_module', 'arguments' => ['module' => 'help']], ['read', 'write', 'admin']);
    $this->assertFalse($ran, $text);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('help'), 'A module was enabled without a yes.');

    // The audit log has what the tool that was run did, not only the
    // gateway's call.
    $lines = json_encode($this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools')->execute()->fetchCol());
    $this->assertStringContainsString('create_user', $lines);
    $this->assertStringContainsString('writer', $lines);
  }

  /**
   * Another module's tool is not reached: Tool Bridge maps it, or nothing.
   *
   * The site builder chooses those one by one on the bridge's form, and the
   * module's door judges them there. The gateway reaches MCP Tools' tools.
   */
  public function testAnotherModulesToolIsNotReached(): void {
    $this->setUpCurrentUser([], ['mcp_tools use gateway'], TRUE);
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'foreign_test_write'], ['read', 'write']);
    $this->assertFalse($ran, $text);
    $this->assertNull($this->container->get('state')->get('foreign_tool_test.wrote'));
    [, $text] = $this->call('mcp_gateway_find', ['query' => 'foreign']);
    $this->assertStringNotContainsString('foreign_test_', $text);
  }

  /**
   * Not on MCP Tools' own server, and run does not reach the gateway.
   */
  public function testTheGatewayIsNotAToolOfItself(): void {
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_gateway_run', 'arguments' => ['tool_name' => 'mcp_tools_get_site_status']]);
    $this->assertFalse($ran, $text);
    [, $text] = $this->call('mcp_gateway_find', ['query' => 'gateway']);
    $this->assertStringNotContainsString('- mcp_gateway_', $text, 'Find lists a gateway tool.');

    $gateway = new ToolApiGateway($this->container->get('plugin.manager.tool'), new ToolApiSchemaConverter(), new NullLogger(), TRUE, 'mcp_tools', NULL, NULL, $this->container->get('mcp_tools.access_manager'));
    $names = array_map(static fn ($tool): string => (string) $tool->name, $gateway->getToolProvider()->getTools());
    $this->assertNotEmpty($names);
    foreach ($names as $name) {
      $this->assertStringNotContainsString('gateway', $name, 'A gateway tool is listed among the tools it reaches.');
    }

    // MCP Tools' tool list leaves them out too.
    [$listed, $text, $data] = $this->call('mcp_tools_list_available', []);
    $this->assertTrue($listed, $text);
    $this->assertStringNotContainsString('mcp_gateway_', json_encode($data));
  }

  /**
   * The way a client of MCP Server calls it: Tool Bridge's own plugin.
   */
  public function testThroughToolBridge(): void {
    $this->setUpCurrentUser([], ['mcp_tools use gateway'], TRUE);
    $storage = $this->container->get('entity_type.manager')->getStorage('mcp_tool_config');
    foreach (['mcp_gateway_find', 'mcp_gateway_run'] as $tool) {
      $storage->create(['id' => $tool, 'tool_id' => $tool, 'status' => TRUE])->save();
    }
    $tools = $this->container->get('plugin.manager.mcp_server.tool');
    $tools->clearCachedDefinitions();
    $client = $this->createStub(ClientGateway::class);
    $text = static fn (CallToolResult $result): string => implode("\n", array_map(static fn ($content): string => (string) ($content->text ?? ''), $result->content));

    // What clients are told of them: run may change the site, so a client
    // that asks before a write asks before run too (as MCP Tools' own
    // gateway says in a session that can write).
    $run = $tools->getDefinition('tool_api__mcp_gateway_run');
    $this->assertFalse($run->readOnly);
    $this->assertTrue($run->destructive);
    $this->assertFalse($run->idempotent);
    $this->assertTrue($tools->getDefinition('tool_api__mcp_gateway_find')->readOnly);
    // And by the names they have there.
    foreach (['tool_api__mcp_gateway_find', 'tool_api__mcp_gateway_run'] as $name) {
      $definition = $tools->getDefinition($name);
      $said = $definition->description . json_encode($definition->inputSchema);
      $this->assertSame(0, preg_match('/(?<!tool_api__)mcp_gateway_(find|describe|run)/', $said), $said);
    }

    $found = $tools->createInstance('tool_api__mcp_gateway_find')->execute(['query' => 'site status'], $client);
    $this->assertFalse($found->isError, $text($found));
    $this->assertStringContainsString('mcp_tools_get_site_status', $text($found));

    // A client's {} for a tool with no inputs, as the MCP SDK decodes it
    // and checks it against the schema the bridge gives (CallToolHandler).
    $arguments = json_decode('{"tool_name": "mcp_tools_get_site_status", "arguments": {}}', TRUE);
    $schema = $tools->getDefinition('tool_api__mcp_gateway_run')->inputSchema;
    // The validator is in Mcp\Server from mcp/sdk 0.10, in Mcp before. Each
    // is made only behind its own class_exists(), so static analysis on
    // either SDK finds no class missing.
    $validator = NULL;
    if (class_exists(SchemaValidator::class)) {
      $validator = new SchemaValidator();
    }
    elseif (class_exists(SdkBeforeTenSchemaValidator::class)) {
      $validator = new SdkBeforeTenSchemaValidator();
    }
    $this->assertNotNull($validator, 'The MCP SDK has a schema validator.');
    $this->assertSame([], $validator->validateAgainstJsonSchema($arguments, $schema), json_encode($schema));
    $ran = $tools->createInstance('tool_api__mcp_gateway_run')->execute($arguments, $client);
    $this->assertFalse($ran->isError, $text($ran));
    $this->assertStringContainsString('drupal_version', json_encode($ran->structuredContent ?? $text($ran)));

    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $ran = $tools->createInstance('tool_api__mcp_gateway_run')->execute(['tool_name' => 'mcp_create_user', 'arguments' => ['username' => 'bridged', 'email' => 'bridged@example.com']], $client);
    $this->assertFalse($ran->isError, $text($ran));
    $this->assertTrue($this->made('bridged'));

    $this->container->get('entity_type.manager')->getStorage('image_style')->create(['name' => 'kept', 'label' => 'Kept'])->save();
    $ran = $tools->createInstance('tool_api__mcp_gateway_run')->execute(['tool_name' => 'mcp_image_styles_delete', 'arguments' => ['style_id' => 'kept', 'force' => TRUE]], $client);
    $this->assertTrue($ran->isError, $text($ran));
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('image_style')->loadUnchanged('kept'), 'A destructive tool ran without a yes.');
  }

  /**
   * The tool that is run needs its own permission, and run needs its own.
   */
  public function testPermissions(): void {
    // setUp's user: the gateway and site health, not users.
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_create_user', 'arguments' => ['username' => 'unpermitted', 'email' => 'unpermitted@example.com']], ['read', 'write']);
    $this->assertFalse($ran, $text);
    $this->assertFalse($this->made('unpermitted'));

    $this->setUpCurrentUser([], ['mcp_tools use site_health', 'mcp_tools use users']);
    [$ran, $text] = $this->call('mcp_gateway_run', ['tool_name' => 'mcp_tools_get_site_status'], ['read', 'write']);
    $this->assertFalse($ran, 'Run worked without its permission: ' . $text);
  }

}
