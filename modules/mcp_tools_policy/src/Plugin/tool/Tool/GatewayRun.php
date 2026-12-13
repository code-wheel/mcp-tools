<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools_policy\Gateway\GatewayToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\Invoker;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Runs one tool of the site by its name, for MCP Server's Tool Bridge.
 *
 * The tool it runs keeps its own rules (GatewayRunner, ToolPolicy): its
 * access, the scopes and modes, the limits, the yes, the audit line.
 *
 * Declared a write with no destructive flag, so clients are told it may
 * change the site and is not safe to repeat (Tool Bridge's hints come from
 * the operation): a client that asks its user before a write asks before
 * run too, as MCP Tools' own gateway says in a session that can write. Its
 * own access is a read's (accessFor()), and it asks no yes of its own
 * (only destructive: TRUE does): the tool it runs decides both.
 */
#[Tool(
  id: 'mcp_gateway_run',
  label: new TranslatableMarkup('Run a tool'),
  description: new TranslatableMarkup('Run one tool of the site by the name tool_api__mcp_gateway_find gave, with its arguments. The tool keeps its own rules: what this connection may do, the limits, and a yes before what it says is destructive. It may change the site, as the tool it runs does.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'tool_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Tool name'),
      description: new TranslatableMarkup('The tool\'s name as tool_api__mcp_gateway_find gives it, e.g. "mcp_tools_get_site_status".'),
      required: TRUE,
    ),
    // Any: a map's schema says object, and the MCP SDK checks a client's {}
    // as an empty list against it, so the call never came here. The runner
    // takes an object, or JSON text of one, and refuses anything else.
    'arguments' => new InputDefinition(
      data_type: 'any',
      label: new TranslatableMarkup('Arguments'),
      description: new TranslatableMarkup('The tool\'s arguments, as an object keyed by input name, e.g. {"type": "article"}. Leave it out for a tool with no inputs. tool_api__mcp_gateway_describe gives them.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'tool' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Tool'),
      description: new TranslatableMarkup('The tool that was run.'),
    ),
    'data' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Data'),
      description: new TranslatableMarkup("What the tool gave: its own outputs, keyed by name."),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup("The tool's message."),
    ),
  ],
)]
class GatewayRun extends GatewayToolBase {

  /**
   * {@inheritdoc}
   *
   * A read's: the gateway's permission and the read scope. Whether the call
   * may write is the access check of the tool it runs.
   */
  public static function accessFor(ToolOperation $operation, AccountInterface $account, AccessManager $accessManager): AccessResultInterface {
    return parent::accessFor(ToolOperation::Read, $account, $accessManager);
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $name = (string) ($input['tool_name'] ?? '');
    // The tool it runs is told who called this one.
    $invoker = $this->getInvoker() ?? new Invoker('mcp_tools_gateway');
    $outcome = $this->runner->run($name, $input['arguments'] ?? [], $invoker);
    $message = $this->wireNames->told($outcome['message']);
    if (!$outcome['success']) {
      return ['success' => FALSE, 'error' => $message] + (array_key_exists('retry_after', $outcome) ? ['retry_after' => $outcome['retry_after']] : []);
    }
    return ['success' => TRUE, 'data' => ['tool' => $name, 'data' => $outcome['data'], 'message' => $message]];
  }

}
