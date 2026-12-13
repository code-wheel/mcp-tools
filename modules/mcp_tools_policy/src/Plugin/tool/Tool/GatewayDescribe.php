<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools_policy\Gateway\GatewayToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Gives one tool's inputs, for MCP Server's Tool Bridge.
 */
#[Tool(
  id: 'mcp_gateway_describe',
  label: new TranslatableMarkup('Describe a tool'),
  description: new TranslatableMarkup('The inputs and hints of one tool of the site, by the name tool_api__mcp_gateway_find gave. tool_api__mcp_gateway_run runs it.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'tool_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Tool name'),
      description: new TranslatableMarkup('The tool\'s name as tool_api__mcp_gateway_find gives it, e.g. "mcp_tools_get_site_status".'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup("The tool's description and its input schema."),
    ),
  ],
)]
class GatewayDescribe extends GatewayToolBase {

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $info = $this->runner->gateway()->getToolInfo((string) ($input['tool_name'] ?? ''));
    return ['success' => TRUE, 'data' => ['message' => $this->text($info) . $this->runHint()]];
  }

}
