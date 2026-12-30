<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\Plugin\AiFunctionCall;

use Drupal\ai\Attribute\FunctionCall;
use Drupal\ai\Base\FunctionCallBase;
use Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface;
use Drupal\ai\Service\FunctionCalling\FunctionCallInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_tools\Mcp\GatewayRunner;
use Drupal\mcp_tools\Mcp\ToolApiGateway;
use Drupal\tool\Tool\Invoker;
use Drupal\mcp_tools\Mcp\Error\FailureText;
use Drupal\mcp_tools\Service\SecretRedactor;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Find, describe or run any tool, as the MCP gateway does, for Drupal AI.
 *
 * Running goes the way of the function call of one tool: Tool API's runner
 * with the site's rules around it, and only a tool whose operation this
 * site opened to Drupal AI (mcp_tools_ai.settings exposed_operations).
 */
#[FunctionCall(
  id: 'mcp_tools_gateway',
  function_name: 'mcp_tools_gateway',
  name: 'MCP Tools gateway',
  description: 'Finds, describes and runs the tools of MCP Tools.',
  group: 'mcp_tools',
  deriver: '\Drupal\mcp_tools_ai\Plugin\AiFunctionCall\Derivative\GatewayFunctionCallDeriver',
)]
final class GatewayFunctionCall extends FunctionCallBase implements ExecutableFunctionCallInterface {

  use UnreadableArgumentsTrait;

  /**
   * How to run a tool, after what find and describe say.
   *
   * An agent has only these three functions. The MCP gateway takes a
   * tool's own name; here it must go through the run function. A model
   * that calls the tool's name anyway (gpt-oss:20b, 30 of 72 tasks in job
   * 34, 2026-11-27) is sent through it by MissingFunctionCallSubscriber,
   * where Drupal AI ended the agent's whole run; the hint saves the turn.
   */
  private const RUN_HINT = "\nThis agent runs a tool only through mcp_tools_execute_tool, with tool_name and arguments: call no other name.";

  /**
   * What finds, describes and runs a tool, with the site's rules around it.
   */
  protected GatewayRunner $runner;

  /**
   * The config factory, for the operations opened to Drupal AI.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The readable output of the last execution.
   */
  protected string $output = '';

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): FunctionCallInterface|static {
    $instance = new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('ai.context_definition_normalizer'),
      $container->get('plugin.manager.ai_data_type_converter'),
    );
    $instance->runner = $container->get('mcp_tools.gateway_runner');
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * @param object|null $object
   *   Unused. Drupal 12 adds it to ExecutableInterface::execute().
   */
  public function execute(?object $object = NULL): void {
    $unreadable = $this->unreadableMessage();
    if ($unreadable !== NULL) {
      $this->output = self::payload(FALSE, $unreadable);
      return;
    }
    // Drupal AI's gateway reaches other modules' tools too, as before.
    $gateway = $this->runner->gateway(TRUE);
    try {
      $this->output = match ($this->getPluginDefinition()['gateway_tool'] ?? '') {
        ToolApiGateway::DISCOVER_TOOL => self::text($gateway->discoverTools($this->value('query'), $this->value('limit') === NULL ? NULL : (int) $this->value('limit'))) . self::RUN_HINT,
        ToolApiGateway::GET_INFO_TOOL => self::text($gateway->getToolInfo((string) $this->value('tool_name'))) . self::RUN_HINT,
        ToolApiGateway::EXECUTE_TOOL => $this->run((string) $this->value('tool_name'), $this->value('arguments')),
        default => 'Error: no gateway tool is bound to this function call.',
      };
    }
    catch (\Throwable $e) {
      $this->output = 'Tool execution failed: ' . FailureText::short(SecretRedactor::redactText($e->getMessage()));
    }
  }

  /**
   * Runs one tool by its name, as the function call of that tool would.
   *
   * GatewayRunner, which MCP Server's run tool shares: only an operation
   * this site opened to Drupal AI, then the tool's rules.
   */
  private function run(string $name, mixed $arguments): string {
    $exposed = $this->configFactory->get('mcp_tools_ai.settings')->get('exposed_operations') ?? ['read', 'explain'];
    $outcome = $this->runner->run($name, $arguments, new Invoker('mcp_tools_ai'), (array) $exposed, 'Drupal AI', TRUE);
    $extra = array_key_exists('retry_after', $outcome) ? ['retry_after' => $outcome['retry_after']] : [];
    return self::payload($outcome['success'], $outcome['message'], $extra, $outcome['data']);
  }

  /**
   * A context value, or NULL when the model gave none.
   */
  private function value(string $name): mixed {
    return array_key_exists($name, $this->getContextDefinitions()) ? $this->getContextValue($name) : NULL;
  }

  /**
   * The text of a gateway result.
   */
  private static function text(object $result): string {
    $parts = [];
    foreach ($result->content ?? [] as $content) {
      $parts[] = (string) ($content->text ?? '');
    }
    return implode("\n", $parts);
  }

  /**
   * An answer in the shape the function call of one tool gives.
   */
  private static function payload(bool $success, string $message, array $extra = [], array $data = []): string {
    return json_encode(['success' => $success, 'message' => $message] + $extra + ['data' => $data], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '';
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->output;
  }

}
