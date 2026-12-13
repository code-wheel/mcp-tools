<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Mcp;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\mcp_tools\Policy\ToolPolicy;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\Invoker;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Psr\Log\NullLogger;

/**
 * Runs one tool by its name, for a gateway that is not MCP Tools' own server.
 *
 * Drupal AI's function call and MCP Server's Tool API tool both take a
 * tool's name and its arguments. The call goes the way the call of that one
 * tool would: only a tool the session is offered (the gateway's own list,
 * by scope and permission), its inputs checked, then Tool API's runner with
 * the site's rules around it (ToolPolicy: the scopes and modes, the limits,
 * the yes or the approval queue, the audit line, and the tool's own access).
 */
final class GatewayRunner {

  public function __construct(
    private readonly PluginManagerInterface $toolManager,
    private readonly ToolPolicy $toolPolicy,
    private readonly AccessManager $accessManager,
  ) {}

  /**
   * The gateway as this session sees it: find and describe.
   *
   * @param bool $allTools
   *   Whether other modules' tools are reached too (those the site ticked
   *   under "Tools of other modules"), or MCP Tools' own only.
   */
  public function gateway(bool $allTools = FALSE): ToolApiGateway {
    return new ToolApiGateway($this->toolManager, new ToolApiSchemaConverter(), new NullLogger(), $allTools, 'mcp_tools', NULL, NULL, $this->accessManager);
  }

  /**
   * Runs a tool by its name.
   *
   * @param string $name
   *   The tool's name, as find gives it.
   * @param mixed $arguments
   *   Its arguments, by input name.
   * @param \Drupal\tool\Tool\Invoker $invoker
   *   Who calls: the way in.
   * @param string[]|null $operations
   *   The operations this way in is opened for (Drupal AI's
   *   exposed_operations), or NULL for every one (the scopes decide).
   * @param string $where
   *   The way in, for the refusal of an operation: "Drupal AI".
   * @param bool $allTools
   *   Whether other modules' tools are reached too, as for gateway().
   *
   * @return array{success: bool, message: string, data: array, retry_after?: int|null}
   *   What the tool said, or why it did not run.
   */
  public function run(string $name, mixed $arguments, Invoker $invoker, ?array $operations = NULL, string $where = '', bool $allTools = FALSE): array {
    $gateway = $this->gateway($allTools);
    $info = $gateway->getToolProvider()->getTool($name);
    $definition = $info === NULL ? NULL : $this->toolManager->getDefinition((string) ($info->metadata['plugin_id'] ?? $name), FALSE);
    if (!$definition instanceof ToolDefinition) {
      return ['success' => FALSE, 'message' => "Unknown tool '$name'." . ToolApiGateway::FIND_HINT, 'data' => []];
    }
    $operation = ($definition->getOperation() ?? ToolOperation::Transform)->value;
    if ($operations !== NULL) {
      $open = array_map('strtolower', $operations);
      if (!in_array($operation, $open, TRUE)) {
        $refused = sprintf("%s is a '%s' tool, and this site opens only %s tools to %s. Nothing was run.", $name, $operation, implode(', ', $open), $where);
        return ['success' => FALSE, 'message' => $refused, 'data' => []];
      }
    }
    // An object, JSON text of one, or nothing. Anything else does not run
    // the tool without what it was given.
    if (is_string($arguments)) {
      $text = trim($arguments);
      $decoded = $text === '' ? NULL : json_decode($text, TRUE);
      $arguments = is_array($decoded) ? $decoded : ($text === '' || $text === 'null' ? [] : $arguments);
    }
    $arguments ??= [];
    if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
      $refused = 'Nothing was run: arguments must be an object keyed by input name, such as {"type": "article"}, or left out. ' . ToolApiGateway::GET_INFO_TOOL . ' gives its inputs.';
      return ['success' => FALSE, 'message' => $refused, 'data' => []];
    }
    $check = (new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()))->validate($definition, $arguments);
    if (!$check['valid']) {
      $problems = array_map(static fn(array $error): string => trim(($error['path'] ?? '') . ' ' . ($error['message'] ?? '')), $check['errors']);
      $refused = 'Nothing was run: the arguments do not fit the tool. ' . implode('; ', $problems) . ' ' . ToolApiGateway::GET_INFO_TOOL . ' gives its inputs.';
      return ['success' => FALSE, 'message' => $refused, 'data' => []];
    }
    $outcome = $this->toolPolicy->run($definition, $arguments, $invoker);
    if ($outcome instanceof ToolRefusal) {
      return ['success' => FALSE, 'message' => $outcome->message, 'data' => []] + ($outcome->reason === ToolRefusal::LIMIT ? ['retry_after' => $outcome->retryAfter] : []);
    }
    $result = $outcome->getResult();
    $denied = !$outcome->hasExecuted() && $result->getFailureCategory() === FailureCategory::Access;
    return [
      'success' => $result->isSuccess(),
      'message' => $denied ? 'Access denied.' : McpToolsToolBase::plainMessage($result->getMessage()),
      'data' => $result->getContextValues(),
    ];
  }

}
