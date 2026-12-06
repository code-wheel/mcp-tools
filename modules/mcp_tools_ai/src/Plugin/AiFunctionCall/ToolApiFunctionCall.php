<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\Plugin\AiFunctionCall;

use Drupal\ai\Attribute\FunctionCall;
use Drupal\ai\Base\FunctionCallBase;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface;
use Drupal\ai\Service\FunctionCalling\FunctionCallInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_tools\Policy\ToolPolicy;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\Invoker;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bridges every MCP Tools (Tool API) tool into a drupal/ai FunctionCall.
 *
 * The concrete per-tool definitions come from
 * \Drupal\mcp_tools_ai\Plugin\AiFunctionCall\Derivative\ToolApiFunctionCallDeriver;
 * this class delegates execution to the underlying Tool API plugin.
 */
#[FunctionCall(
  id: 'mcp_tools_tool',
  function_name: 'mcp_tools_tool',
  name: 'MCP Tools tool',
  description: 'Executes a Drupal Tool API tool provided by MCP Tools.',
  group: 'mcp_tools',
  deriver: '\Drupal\mcp_tools_ai\Plugin\AiFunctionCall\Derivative\ToolApiFunctionCallDeriver',
)]
final class ToolApiFunctionCall extends FunctionCallBase implements ExecutableFunctionCallInterface {

  /**
   * The Tool API plugin manager.
   */
  protected PluginManagerInterface $toolManager;

  /**
   * What runs a tool: Tool API's runner, with the site's rules around it.
   */
  protected ToolPolicy $toolPolicy;

  /**
   * The config factory, for the operations the site opens to Drupal AI.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * Captured readable output from the last execution.
   */
  protected string $output = '';

  /**
   * The arguments of the model that could not be read, by input name.
   *
   * @var array<string, string>
   */
  protected array $unreadable = [];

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
    $instance->toolManager = $container->get('plugin.manager.tool');
    $instance->toolPolicy = $container->get('mcp_tools.tool_policy');
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   *
   * Drupal AI reads the model's arguments in here, before the call runs,
   * and throws for a value it cannot read: a word where an object belongs,
   * JSON with a brace too many. Nothing above catches that, so the agent's
   * whole run would end. The model is told instead, as for any failed call.
   */
  public function populateValues(ToolsFunctionOutput $output) {
    $this->unreadable = [];
    try {
      parent::populateValues($output);
    }
    catch (\Throwable $e) {
      // Which ones: try each argument on its own.
      foreach ($output->getArguments() as $argument) {
        $name = $argument->getName();
        if (!array_key_exists($name, $this->getContextDefinitions())) {
          continue;
        }
        try {
          $this->setContextValue($name, $argument->getValue());
        }
        catch (\Throwable $each) {
          $this->unreadable[$name] = $each->getMessage();
        }
      }
      if ($this->unreadable === []) {
        $this->unreadable['arguments'] = $e->getMessage();
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param object|null $object
   *   Unused. Drupal 12 adds it to ExecutableInterface::execute().
   */
  public function execute(?object $object = NULL): void {
    $tool_id = $this->getPluginDefinition()['tool_api_id'] ?? NULL;
    if (!$tool_id) {
      $this->output = 'Error: no Tool API id bound to this function call.';
      return;
    }

    if ($this->unreadable !== []) {
      $problems = [];
      foreach ($this->unreadable as $name => $problem) {
        $type = $name === 'arguments' ? '' : ' (' . $this->getContextDefinition($name)->getDataType() . ')';
        $problems[] = '"' . $name . '"' . $type . ': ' . $problem;
      }
      $payload = [
        'success' => FALSE,
        'message' => 'Nothing was run: these inputs could not be read. ' . implode(' ', $problems) . ' Send each one in the type its description names and call the tool again.',
        'data' => [],
      ];
      $this->output = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '';
      return;
    }

    try {
      $definition = $this->toolManager->getDefinition($tool_id);
      assert($definition instanceof ToolDefinition);
      // The other modules the site chose. This function call can be from a
      // list made before the choice changed (review of beta34, 2026-11-28).
      if (!OtherModules::offered($definition, TRUE)) {
        $this->output = json_encode([
          'success' => FALSE,
          'message' => sprintf("Nothing was run: this site does not offer the tools of the module '%s'. A person ticks it under \"Tools of other modules\" on the MCP Tools settings page.", $definition->getProvider()),
          'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '';
        return;
      }

      // The operations the site opens to Drupal AI, as now: an agent kept
      // a write tool's function call from a list made before the site
      // closed writes, and it ran (audit of 1.0.0-beta43). The gateway
      // asks the same.
      $operation = ($definition->getOperation() ?? ToolOperation::Transform)->value;
      $exposed = $this->configFactory->get('mcp_tools_ai.settings')->get('exposed_operations') ?? ['read', 'explain'];
      $open = array_map('strtolower', (array) $exposed);
      if (!in_array($operation, $open, TRUE)) {
        $this->output = json_encode([
          'success' => FALSE,
          'message' => sprintf("Nothing was run: this is a '%s' tool, and this site opens only %s tools to Drupal AI.", $operation, implode(', ', $open)),
          'data' => [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '';
        return;
      }

      // Tool API tools read inputs from their own typed values, not from
      // execute() arguments: hand over each provided context value.
      $values = [];
      foreach (array_keys($this->getContextDefinitions()) as $name) {
        $value = $this->getContextValue($name);
        if ($value !== NULL) {
          $values[$name] = $value;
        }
      }

      // Drupal AI does not check access before it executes a function call.
      // Tool API's runner does: the declared permission, the inputs, the
      // tool's own access check. Around it are the site's rules for a tool
      // of another provider: scopes, read-only mode, the write limits and
      // the audit line, the same as when the MCP server runs it.
      $outcome = $this->toolPolicy->run($definition, $values, new Invoker('mcp_tools_ai'));

      if ($outcome instanceof ToolRefusal) {
        $payload = ['success' => FALSE, 'message' => $outcome->message, 'data' => []];
        if ($outcome->reason === ToolRefusal::LIMIT) {
          $payload['retry_after'] = $outcome->retryAfter;
        }
      }
      else {
        $result = $outcome->getResult();
        $denied = !$outcome->hasExecuted() && $result->getFailureCategory() === FailureCategory::Access;
        $payload = [
          'success' => $result->isSuccess(),
          // A denial says no more than that. Tool API's own text names
          // the permission that is missing.
          'message' => $denied ? 'Access denied.' : McpToolsToolBase::plainMessage($result->getMessage()),
          'data' => $result->getContextValues(),
        ];
      }
      $this->output = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '';
    }
    catch (\Throwable $e) {
      $this->output = 'Tool execution failed: ' . $e->getMessage();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getReadableOutput(): string {
    return $this->output;
  }

}
