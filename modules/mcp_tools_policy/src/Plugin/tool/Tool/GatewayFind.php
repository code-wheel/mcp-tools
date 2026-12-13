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
 * Finds a tool of the site by keyword, for MCP Server's Tool Bridge.
 */
#[Tool(
  id: 'mcp_gateway_find',
  label: new TranslatableMarkup('Find tools'),
  description: new TranslatableMarkup("This site's tools are not all in your list: find any of them by keyword here, before you say there is no tool for something. Each match comes with its description and the names of its inputs. tool_api__mcp_gateway_describe gives a tool's inputs, and tool_api__mcp_gateway_run runs it."),
  operation: ToolOperation::Read,
  input_definitions: [
    'query' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Query'),
      description: new TranslatableMarkup('Search term matched against tool name, label, description, and provider, e.g. "content type". Leave it out for a short overview of the tools by area.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Maximum matching tools to return (default 25, max 100).'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('The matching tools, each with its description and inputs.'),
    ),
  ],
)]
class GatewayFind extends GatewayToolBase {

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $query = isset($input['query']) && $input['query'] !== '' ? (string) $input['query'] : NULL;
    $limit = isset($input['limit']) ? (int) $input['limit'] : NULL;
    $found = $this->runner->gateway()->discoverTools($query, $limit);
    return ['success' => TRUE, 'data' => ['message' => $this->text($found) . $this->runHint()]];
  }

}
