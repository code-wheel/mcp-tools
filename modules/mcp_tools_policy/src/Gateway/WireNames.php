<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Gateway;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Mcp\ToolApiGateway;

/**
 * The names a client of MCP Server knows the gateway's tools by.
 *
 * Tool Bridge serves a tool as "tool_api__" and the id of its mapping. The
 * gateway's texts name its tools as MCP Tools' own server does
 * (mcp_tools_execute_tool): a client of MCP Server has no tool of that
 * name, and a model that calls it gets nothing.
 */
final class WireNames {

  /**
   * The gateway's tools: the name its texts use => the Tool API tool.
   */
  public const TOOLS = [
    ToolApiGateway::DISCOVER_TOOL => 'mcp_gateway_find',
    ToolApiGateway::GET_INFO_TOOL => 'mcp_gateway_describe',
    ToolApiGateway::EXECUTE_TOOL => 'mcp_gateway_run',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The name a client sees for a Tool API tool: its mapping's wire name.
   */
  public function of(string $toolId): string {
    $configs = $this->entityTypeManager->getStorage('mcp_tool_config')->loadByProperties(['tool_id' => $toolId]);
    usort($configs, static fn ($a, $b): int => (int) $b->status() <=> (int) $a->status());
    foreach ($configs as $config) {
      if (method_exists($config, 'getMcpWireName')) {
        return (string) $config->getMcpWireName();
      }
    }
    return 'tool_api__' . $toolId;
  }

  /**
   * A text of the gateway with the names the client knows.
   */
  public function told(string $text): string {
    $names = [];
    foreach (self::TOOLS as $said => $toolId) {
      $names[$said] = $this->of($toolId);
    }
    return strtr($text, $names);
  }

}
