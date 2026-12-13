<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Gateway;

use Drupal\mcp_tools\Mcp\GatewayRunner;
use Drupal\mcp_tools\Tool\GatewayToolInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Mcp\Schema\Result\CallToolResult;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * What the gateway's three tools for MCP Server share.
 *
 * GatewayRunner finds, describes and runs, as for Drupal AI; WireNames puts
 * the names the client knows into the texts.
 */
abstract class GatewayToolBase extends McpToolsToolBase implements GatewayToolInterface {

  protected const MCP_CATEGORY = 'gateway';

  /**
   * Finds, describes and runs tools, with the site's rules.
   */
  protected GatewayRunner $runner;

  /**
   * The names a client of MCP Server knows.
   */
  protected WireNames $wireNames;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->runner = $container->get('mcp_tools.gateway_runner');
    $instance->wireNames = new WireNames($container->get('entity_type.manager'));
    return $instance;
  }

  /**
   * How to run what find and describe gave.
   *
   * A model calls a tool it found by the tool's own name, and this server
   * has none of that name: on Drupal AI that ended the agent's run (30 of
   * 72 tasks of gpt-oss:20b, 2026-11-27, before its run hint).
   */
  protected function runHint(): string {
    return sprintf("\nRun one with %s, giving tool_name and arguments: this server has no tool by the tool's own name.", $this->wireNames->of('mcp_gateway_run'));
  }

  /**
   * The text of a gateway result, with the names the client knows.
   */
  protected function text(CallToolResult $result): string {
    $parts = [];
    foreach ($result->content ?? [] as $content) {
      $parts[] = (string) ($content->text ?? '');
    }
    return $this->wireNames->told(implode("\n", $parts));
  }

}
