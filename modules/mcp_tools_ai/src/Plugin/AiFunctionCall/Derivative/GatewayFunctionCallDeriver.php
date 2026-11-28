<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\Plugin\AiFunctionCall\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Discovery\ContainerDeriverInterface;
use Drupal\mcp_tools\Mcp\ToolApiGateway;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The gateway's three tools as Drupal AI function calls: find, describe, run.
 *
 * An agent inside the site gets each tool as a function call, and all of
 * them do not fit a local model's context. With these three it can reach
 * every tool, as an MCP client in gateway mode does. Their names,
 * descriptions and inputs are the gateway's own, so the texts do not drift.
 */
final class GatewayFunctionCallDeriver extends DeriverBase implements ContainerDeriverInterface {

  /**
   * Drupal data types for the JSON schema types the gateway's inputs use.
   */
  private const TYPES = [
    'string' => 'string',
    'integer' => 'integer',
    'number' => 'float',
    'boolean' => 'boolean',
    'object' => 'map',
  ];

  public function __construct(
    private readonly PluginManagerInterface $toolManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, $base_plugin_id): self {
    return new self($container->get('plugin.manager.tool'));
  }

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    $this->derivatives = [];
    $gateway = new ToolApiGateway($this->toolManager, new ToolApiSchemaConverter(), new NullLogger(), TRUE);
    foreach ($gateway->getGatewayTools() as $tool) {
      $name = (string) $tool['name'];
      $definition = $base_plugin_definition;
      $definition['id'] = $base_plugin_definition['id'] . ':' . $name;
      $definition['name'] = $name;
      $definition['description'] = (string) $tool['description'];
      $definition['group'] = 'mcp_tools';
      $definition['function_name'] = $name;
      $definition['gateway_tool'] = $name;
      $definition['context_definitions'] = [];
      $schema = $tool['inputSchema'] ?? [];
      foreach ((array) ($schema['properties'] ?? []) as $input => $property) {
        // A type may be a list, such as ["string", "null"].
        $type = array_values(array_diff((array) ($property['type'] ?? 'string'), ['null']))[0] ?? 'string';
        $definition['context_definitions'][$input] = new ContextDefinition(
          data_type: self::TYPES[$type] ?? 'string',
          label: (string) $input,
          required: in_array($input, (array) ($schema['required'] ?? []), TRUE),
          description: (string) ($property['description'] ?? ''),
        );
      }
      $this->derivatives[$name] = $definition;
    }
    return $this->derivatives;
  }

}
