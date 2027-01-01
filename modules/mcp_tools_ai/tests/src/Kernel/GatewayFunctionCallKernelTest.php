<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_ai\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The gateway's find, describe and run, as Drupal AI function calls.
 *
 * An agent inside the site got each tool as a function call, and all of
 * them do not fit a local model. With these three it reaches every tool.
 * Running keeps the rules of the function call of one tool: the tool's
 * access, the site's rules, and only the operations opened to Drupal AI.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_ai')]
final class GatewayFunctionCallKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'update', 'ai', 'tool', 'mcp_tools', 'mcp_tools_ai'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['mcp_tools', 'mcp_tools_ai']);
    // The first account is uid 1, which passes every permission check.
    $this->createUser();
  }

  /**
   * Makes one of the three, gives it its values, runs it, returns the text.
   */
  private function call(string $tool, array $values): string {
    $fc = $this->container->get('plugin.manager.ai.function_calls')->createInstance('mcp_tools_gateway:' . $tool);
    foreach ($values as $name => $value) {
      $fc->setContextValue($name, $value);
    }
    $fc->execute();
    return $fc->getReadableOutput();
  }

  /**
   * Find, describe and run reach a tool; the rules of one tool hold.
   */
  public function testFindDescribeAndRunReachEveryTool(): void {
    $ids = array_keys($this->container->get('plugin.manager.ai.function_calls')->getDefinitions());
    foreach (['mcp_tools_discover_tools', 'mcp_tools_get_tool_info', 'mcp_tools_execute_tool'] as $tool) {
      $this->assertContains('mcp_tools_gateway:' . $tool, $ids);
    }

    $this->setUpCurrentUser([], ['mcp_tools use site_health', 'administer site configuration']);
    $this->assertStringContainsString('mcp_tools_get_site_status', $this->call('mcp_tools_discover_tools', ['query' => 'site status']));
    $this->assertStringContainsString('mcp_tools_get_site_status', $this->call('mcp_tools_get_tool_info', ['tool_name' => 'mcp_tools_get_site_status']));
    // An agent has only these three functions. Drupal AI ends the agent's
    // whole run when the model calls a name it does not have (seen with
    // gpt-oss:20b, job 34, 30 of 72 tasks), so find and describe say how
    // to run a tool.
    foreach (['mcp_tools_discover_tools' => ['query' => 'site status'], 'mcp_tools_get_tool_info' => ['tool_name' => 'mcp_tools_get_site_status']] as $tool => $values) {
      $this->assertStringContainsString('only through mcp_tools_execute_tool', $this->call($tool, $values), $tool);
    }

    $ran = json_decode($this->call('mcp_tools_execute_tool', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => []]), TRUE);
    $this->assertTrue($ran['success'] ?? FALSE, json_encode($ran));
    $this->assertArrayHasKey('drupal_version', $ran['data']);

    // An unknown name points back to find.
    $unknown = json_decode($this->call('mcp_tools_execute_tool', ['tool_name' => 'mcp_tools_get_site_statsu', 'arguments' => []]), TRUE);
    $this->assertFalse($unknown['success']);
    $this->assertStringContainsString('mcp_tools_discover_tools', $unknown['message']);

    // Without the tool's permission: refused, and no data.
    $this->setUpCurrentUser();
    $output = $this->call('mcp_tools_execute_tool', ['tool_name' => 'mcp_tools_get_site_status', 'arguments' => []]);
    $this->assertFalse(json_decode($output, TRUE)['success'], $output);
    $this->assertStringNotContainsString('drupal_version', $output);
  }

  /**
   * Both kinds of function call get the data type converter manager.
   *
   * Without it Drupal AI warns (deprecated in ai 1.2.0, required in 2.0.0,
   * still so in 1.6.0-beta1).
   */
  public function testTheConverterManagerIsGiven(): void {
    $manager = $this->container->get('plugin.manager.ai.function_calls');
    foreach (['mcp_tools_gateway:mcp_tools_discover_tools', 'mcp_tools_tool:mcp_tools_get_site_status'] as $id) {
      $property = new \ReflectionProperty($manager->createInstance($id), 'data_type_converter_manager');
      $this->assertNotNull($property->getValue($manager->createInstance($id)), $id);
    }
  }

  /**
   * Arguments the run function cannot read are answered, not thrown.
   *
   * Drupal AI reads a model's arguments into the function call before it
   * runs it, as YAML for an object, and throws for one it cannot read; the
   * agent's whole run ended ("Malformed inline YAML string", gpt-oss:20b,
   * 2 of 72 tasks with the three, 2026-12-08). The function call of one
   * tool answered this already.
   */
  public function testArgumentsThatCannotBeReadAreAnsweredNotThrown(): void {
    $this->installConfig(['system']);
    $this->setUpCurrentUser([], [], TRUE);
    $manager = $this->container->get('plugin.manager.ai.function_calls');
    $input = $manager->createInstance('mcp_tools_gateway:mcp_tools_execute_tool')->normalize();

    foreach (['a string left open' => '{"name":"system.site}', 'a brace too many' => '{"name":"system.site"}}'] as $case => $arguments) {
      // The way an agent gets there: from the model's call to the plugin.
      $fc = $manager->convertToolResponseToObject(new ToolsFunctionOutput($input, 'call_1', ['tool_name' => 'mcp_tools_get_config', 'arguments' => $arguments]));
      $fc->execute();
      $result = json_decode($fc->getReadableOutput(), TRUE);
      $this->assertIsArray($result, $case . ': ' . $fc->getReadableOutput());
      $this->assertFalse($result['success'], $case);
      $this->assertStringContainsString('"arguments"', $result['message'], $case);
      $this->assertStringContainsString('Nothing was run', $result['message'], $case);
    }

    // Arguments that can be read go to the tool.
    $fc = $manager->convertToolResponseToObject(new ToolsFunctionOutput($input, 'call_2', ['tool_name' => 'mcp_tools_get_config', 'arguments' => ['name' => 'system.site']]));
    $fc->execute();
    $this->assertSame('system.site', json_decode($fc->getReadableOutput(), TRUE)['data']['name'] ?? NULL, $fc->getReadableOutput());
  }

  /**
   * A write tool is not run while the site opens only read tools.
   */
  public function testRunKeepsToTheOperationsOpenedToDrupalAi(): void {
    $this->enableModules(['foreign_tool_test']);
    $this->setUpCurrentUser();
    // With the write scope the tool is listed; only the operations opened
    // to Drupal AI stand in the way. Without it, the gateway does not even
    // list the tool, as for an MCP client.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $refused = json_decode($this->call('mcp_tools_execute_tool', ['tool_name' => 'foreign_test_write', 'arguments' => []]), TRUE);
    $this->assertFalse($refused['success'] ?? TRUE, json_encode($refused));
    $this->assertStringContainsString('read', $refused['message']);
    $this->assertStringContainsString('Nothing was run', $refused['message']);
  }

}
