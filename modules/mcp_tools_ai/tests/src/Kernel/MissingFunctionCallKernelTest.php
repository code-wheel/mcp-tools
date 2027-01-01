<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_ai\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\ai\Event\PostStreamingResponseEvent;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\ai\OperationType\Chat\Tools\ToolsInput;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_ai_test\EventSubscriber\NameReader;
use Drupal\mcp_tools_ai_test\Plugin\AiProvider\FakeOpenAiProvider;
use Drupal\Tests\user\Traits\UserCreationTrait;
use OpenAI\Responses\Chat\CreateResponse;
use OpenAI\Testing\ClientFake;

/**
 * A model's call to a function its agent does not have: an answer, not a crash.
 *
 * Drupal AI 1.5 and 1.6 end the agent's whole run then. Its OpenAI-style
 * providers (Ollama's among them) make a tool call without a name, and the
 * first thing that reads the name throws ("Typed property
 * ToolsFunctionOutput::$name must not be accessed before initialization").
 * A streamed answer keeps the name, and the agent then throws "Function
 * with name ... not found". Local models do it now and then: gpt-oss:20b
 * with the gateway's three, 30 of 72 tasks in job 34 (2026-11-27), mostly
 * by calling a tool by the name find gave it.
 *
 * The model's answer goes through Drupal AI's own provider code and events,
 * with a listener that reads every call's name at AI Logging's priority
 * (mcp_tools_ai_test's NameReader). Each call is then made into a function
 * call as AI Agents makes it, and run; AI Agents' own checks before a run
 * (usage limits, validateTool) are not here: the model runs of
 * eval/run_drupal_ai.php go through them.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_ai')]
final class MissingFunctionCallKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * The gateway's three, as an agent with them is given them.
   */
  private const GATEWAY = [
    'mcp_tools_gateway:mcp_tools_discover_tools',
    'mcp_tools_gateway:mcp_tools_get_tool_info',
    'mcp_tools_gateway:mcp_tools_execute_tool',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'update', 'ai', 'tool', 'mcp_tools', 'mcp_tools_ai', 'mcp_tools_ai_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['mcp_tools', 'mcp_tools_ai']);
    // The first account is uid 1, which passes every permission check.
    $this->createUser();
    $this->setUpCurrentUser([], ['mcp_tools use site_health', 'administer site configuration']);
  }

  /**
   * The chat input an agent sends: a question and the functions it has.
   */
  private function input(array $function_ids): ChatInput {
    $manager = $this->container->get('plugin.manager.ai.function_calls');
    $tools = new ToolsInput();
    foreach ($function_ids as $id) {
      $tools->setFunction($manager->createInstance($id)->normalize());
    }
    $input = new ChatInput([new ChatMessage('user', 'What version of Drupal is this site on?')]);
    $input->setChatTools($tools);
    return $input;
  }

  /**
   * Asks the fake model; it answers with these calls (name => arguments).
   */
  private function ask(array $function_ids, array $calls): ChatOutput {
    $tool_calls = [];
    foreach ($calls as $name => $arguments) {
      $tool_calls[] = [
        'id' => 'call_' . count($tool_calls),
        'type' => 'function',
        'function' => ['name' => $name, 'arguments' => json_encode((object) $arguments)],
      ];
    }
    FakeOpenAiProvider::$fake = new ClientFake([
      CreateResponse::from([
        'id' => 'chatcmpl-1',
        'object' => 'chat.completion',
        'created' => 1_765_000_000,
        'model' => 'fake',
        'choices' => [
          [
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => NULL, 'tool_calls' => $tool_calls],
            'finish_reason' => 'tool_calls',
          ],
        ],
        'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
      ], CreateResponse::fakeResponseMetaInformation()),
    ]);
    return $this->container->get('ai.provider')->createInstance('mcp_tools_ai_test')->chat($this->input($function_ids), 'fake');
  }

  /**
   * Makes each call of the answer into a function call and runs it.
   *
   * @return array
   *   For each call: its name, the output and the id it answers.
   */
  private function runCalls(ChatMessage $message): array {
    $manager = $this->container->get('plugin.manager.ai.function_calls');
    $ran = [];
    foreach ($message->getTools() as $tool) {
      $function = $manager->convertToolResponseToObject($tool);
      $function->execute();
      $ran[] = [$tool->getName(), $function->getReadableOutput(), $function->getToolsId()];
    }
    return $ran;
  }

  /**
   * A gateway agent's call of a tool by its own name runs through the run.
   *
   * The name is the one find gave; the agent has only the three. The call
   * goes through mcp_tools_execute_tool, with its rules: what the model
   * meant is done, and nothing an agent with the three could not do.
   */
  public function testAToolCalledByItsOwnNameRunsThroughTheRunFunction(): void {
    $ran = $this->runCalls($this->ask(self::GATEWAY, ['mcp_tools_get_site_status' => []])->getNormalized());
    $this->assertCount(1, $ran);
    $this->assertSame(['mcp_tools_execute_tool'], NameReader::$seen, 'A listener after ours did not read the new name.');
    [$name, $output, $id] = $ran[0];
    $this->assertSame('mcp_tools_execute_tool', $name);
    $this->assertSame('call_0', $id, 'The answer must go back to the call the model made.');
    $result = json_decode($output, TRUE);
    $this->assertTrue($result['success'] ?? FALSE, $output);
    $this->assertArrayHasKey('drupal_version', $result['data']);

    // The run's rules hold: a write tool on a site that opens read and
    // explain is refused, not run.
    $this->enableModules(['foreign_tool_test']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    [, $refused] = $this->runCalls($this->ask(self::GATEWAY, ['foreign_test_write' => []])->getNormalized())[0];
    $this->assertStringContainsString("is a 'write' tool", $refused);
    $this->assertStringContainsString('Nothing was run', $refused);
  }

  /**
   * The call's arguments go to the tool.
   */
  public function testTheArgumentsGoAlong(): void {
    $this->installConfig(['system']);
    $this->setUpCurrentUser([], [], TRUE);
    [[$name, $output]] = $this->runCalls($this->ask(self::GATEWAY, ['mcp_tools_get_config' => ['name' => 'system.site']])->getNormalized());
    $this->assertSame('mcp_tools_execute_tool', $name);
    $result = json_decode($output, TRUE);
    $this->assertTrue($result['success'] ?? FALSE, $output);
    $this->assertSame('system.site', $result['data']['name'] ?? NULL, $output);
  }

  /**
   * Two calls of tools the agent lacks each run as the one it named.
   */
  public function testEachCallKeepsItsOwnName(): void {
    $this->installConfig(['system']);
    $this->setUpCurrentUser([], [], TRUE);
    $ran = $this->runCalls($this->ask(self::GATEWAY, [
      'mcp_tools_get_config' => ['name' => 'system.site'],
      'mcp_tools_get_site_status' => [],
    ])->getNormalized());
    $this->assertSame(['call_0', 'call_1'], array_column($ran, 2));
    $this->assertSame('system.site', json_decode($ran[0][1], TRUE)['data']['name'] ?? NULL, $ran[0][1]);
    $this->assertArrayHasKey('drupal_version', json_decode($ran[1][1], TRUE)['data'] ?? [], $ran[1][1]);
  }

  /**
   * A name nobody has, on an agent without the gateway, gets an answer.
   */
  public function testANameNobodyHasIsAnswered(): void {
    $message = $this->ask(['mcp_tools_tool:mcp_tools_get_site_status'], ['mcp_tools_list_everything' => ['all' => TRUE]])->getNormalized();
    [[$name, $output, $id]] = $this->runCalls($message);
    $this->assertSame('mcp_tools_missing_function', $name);
    $this->assertSame('call_0', $id);
    $this->assertStringContainsString("no function named 'mcp_tools_list_everything'", $output);
    $this->assertStringContainsString('Nothing was run', $output);
    // The model's turn, as the next request sends it back, names a call.
    $this->assertSame('mcp_tools_missing_function', $message->getRenderedTools()[0]['function']['name']);
  }

  /**
   * A function the site has but the agent was not given is not run.
   *
   * Drupal AI finds a function call by name among every one the site has,
   * not the agent's. Giving a nameless call its name back would run a
   * function the agent was never given.
   */
  public function testAFunctionTheAgentWasNotGivenIsNotRun(): void {
    $ran = $this->runCalls($this->ask(['mcp_tools_tool:mcp_tools_get_site_status'], ['mcp_tools_discover_tools' => ['query' => 'site']])->getNormalized());
    [[$name, $output]] = $ran;
    $this->assertSame('mcp_tools_missing_function', $name);
    $this->assertStringNotContainsString('mcp_tools_get_site_status', $output, 'The search ran.');
  }

  /**
   * A call the agent has is left as it is, beside one it has not.
   */
  public function testACallTheAgentHasIsLeftAlone(): void {
    $message = $this->ask(['mcp_tools_tool:mcp_tools_get_site_status'], [
      'mcp_tools__mcp_tools_get_site_status' => [],
      'mcp_tools_list_everything' => [],
    ])->getNormalized();
    [$offered, $missing] = $message->getTools();
    $this->assertNotNull($offered->getInputFunction());
    $this->assertSame('mcp_tools__mcp_tools_get_site_status', $offered->getName());
    $this->assertSame('mcp_tools_missing_function', $missing->getName());
    [[, $output]] = $this->runCalls($message);
    $this->assertArrayHasKey('drupal_version', json_decode($output, TRUE)['data'] ?? [], $output);
  }

  /**
   * A streamed answer keeps the name; the agent then threw "not found".
   */
  public function testAStreamedCallToAMissingFunctionIsAnswered(): void {
    // As Drupal AI assembles a streamed answer's calls.
    $call = new ToolsFunctionOutput(NULL, 'call_9', []);
    $call->setName('mcp_tools_get_site_status');
    $message = new ChatMessage('assistant', '');
    $message->setTools([$call]);
    $event = new PostStreamingResponseEvent('thread', 'mcp_tools_ai_test', 'chat', [], $this->input(self::GATEWAY), 'fake', new ChatOutput($message, [], []));
    $this->container->get('event_dispatcher')->dispatch($event, PostStreamingResponseEvent::EVENT_NAME);

    [[$name, $output, $id]] = $this->runCalls($message);
    $this->assertSame('mcp_tools_execute_tool', $name);
    $this->assertSame('call_9', $id);
    $this->assertArrayHasKey('drupal_version', json_decode($output, TRUE)['data'] ?? [], $output);
  }

  /**
   * A streamed call of a function the site has, not given to the agent.
   *
   * The streamed answer keeps the name, and Drupal AI finds a function
   * call by name among all of the site's: it ran.
   */
  public function testAStreamedCallOfAFunctionTheAgentWasNotGivenIsNotRun(): void {
    $call = new ToolsFunctionOutput(NULL, 'call_3', []);
    $call->setName('mcp_tools_discover_tools');
    $call->addArguments(['query' => 'site']);
    $message = new ChatMessage('assistant', '');
    $message->setTools([$call]);
    $event = new PostStreamingResponseEvent('thread', 'mcp_tools_ai_test', 'chat', [], $this->input(['mcp_tools_tool:mcp_tools_get_site_status']), 'fake', new ChatOutput($message, [], []));
    $this->container->get('event_dispatcher')->dispatch($event, PostStreamingResponseEvent::EVENT_NAME);

    [[$name, $output]] = $this->runCalls($message);
    $this->assertSame('mcp_tools_missing_function', $name);
    $this->assertStringNotContainsString('mcp_tools_get_site_status', $output, 'The search ran.');
  }

}
