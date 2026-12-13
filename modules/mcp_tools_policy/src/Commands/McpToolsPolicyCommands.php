<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Commands;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Tool\GatewayToolInterface;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * MCP Tools' tools on MCP Server, in one step.
 */
class McpToolsPolicyCommands extends DrushCommands {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly PluginManagerInterface $toolManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.tool'),
    );
  }

  /**
   * Maps the site's MCP Tools tools into MCP Server's Tool Bridge.
   *
   * Tool Bridge serves a Tool API tool once it has a config of its own (a
   * form per tool). This makes one for each tool of an enabled MCP Tools
   * module; mcp_tools_policy holds them to MCP Tools' rules on MCP
   * Server. Another module's mappings are never touched.
   */
  #[CLI\Command(name: 'mcp-tools:bridge', aliases: ['mcp-bridge'])]
  #[CLI\Option(name: 'read-only', description: 'Map only the tools that read')]
  #[CLI\Option(name: 'remove', description: "Take away MCP Tools' mappings (and only those)")]
  #[CLI\Option(name: 'gateway', description: "Map only the gateway's three tools (find, describe, run), which reach every tool")]
  #[CLI\Usage(name: 'drush mcp-tools:bridge', description: 'Serve every enabled MCP Tools tool through MCP Server')]
  #[CLI\Usage(name: 'drush mcp-tools:bridge --read-only', description: 'Serve only the tools that read')]
  #[CLI\Usage(name: 'drush mcp-tools:bridge --gateway', description: 'Serve the gateway: every tool through three, for about 660 tokens')]
  public function bridge(array $options = ['read-only' => FALSE, 'remove' => FALSE, 'gateway' => FALSE]): int {
    $gatewayAsked = !empty($options['gateway']);
    if ($gatewayAsked && !empty($options['read-only']) && empty($options['remove'])) {
      $this->io()->error("--read-only picks the tools that read, one by one, and would leave out the gateway's run. With --gateway, what run may do is what the connection may do: give MCP Server's connections only the read scope (Default scopes, in MCP Tools' settings). Nothing was mapped.");
      return 1;
    }
    $storage = $this->entityTypeManager->getStorage('mcp_tool_config');
    $ours = [];
    $oneByOne = [];
    foreach ($this->toolManager->getDefinitions() as $id => $definition) {
      if ($definition instanceof ToolDefinition && str_starts_with((string) ($definition->getProvider() ?? ''), 'mcp_tools')) {
        // The gateway's three reach every tool: mapped with --gateway, not
        // among the tools mapped one by one. --remove alone takes away
        // both; with --gateway, the three only.
        $gateway = is_a((string) $definition->getClass(), GatewayToolInterface::class, TRUE);
        if ((!empty($options['remove']) && !$gatewayAsked) || $gateway === $gatewayAsked) {
          $ours[(string) $id] = $definition;
        }
        elseif (!$gateway) {
          $oneByOne[(string) $id] = $definition;
        }
      }
    }
    $existing = [];
    foreach ($storage->loadMultiple() as $config) {
      $existing[(string) $config->get('tool_id')] = $config;
    }

    if (!empty($options['remove'])) {
      $gone = 0;
      // Only the mappings this command makes: named as their tool. One a
      // person made by hand, under a name of their own, stays.
      foreach (array_intersect_key($existing, $ours) as $toolId => $config) {
        if ((string) $config->id() !== $toolId) {
          continue;
        }
        $config->delete();
        $gone++;
      }
      $this->io()->success(sprintf('Took away %d MCP Tools mappings from Tool Bridge. Mappings of other modules stay.', $gone));
      return 0;
    }

    $made = 0;
    $already = 0;
    $skipped = [];
    foreach ($ours as $id => $definition) {
      if (!empty($options['read-only']) && $definition->getOperation() !== ToolOperation::Read) {
        continue;
      }
      if (isset($existing[$id])) {
        $already++;
        continue;
      }
      // Tool Bridge takes [a-z0-9_]{1,54}; every MCP Tools id fits.
      if (!preg_match('/^[a-z0-9_]{1,54}$/', $id) || $storage->load($id) !== NULL) {
        $skipped[] = $id;
        continue;
      }
      $storage->create([
        'id' => $id,
        'tool_id' => $id,
        'status' => TRUE,
      ])->save();
      $made++;
    }

    $this->io()->success(sprintf('Mapped %d MCP Tools tools into Tool Bridge%s.', $made, $already ? " ($already were mapped already)" : ''));
    if ($gatewayAsked) {
      $this->io()->text("Clients see them as tool_api__mcp_gateway_find, tool_api__mcp_gateway_describe and tool_api__mcp_gateway_run. Each tool that is run keeps its own rules and permission; a user needs 'Use the MCP Tools gateway on MCP Server' to call the three.");
      $still = count(array_intersect_key($existing, $oneByOne));
      if ($still > 0) {
        $this->io()->note(sprintf("%d MCP Tools tools are still mapped one by one, and a client is sent each of them too (about %s tokens). For the gateway alone: drush mcp-tools:bridge --remove, then drush mcp-tools:bridge --gateway.", $still, number_format($still * 300)));
      }
    }
    foreach ($skipped as $id) {
      $this->io()->text("Not mapped: $id (a config of that name is there, for another tool).");
    }
    $this->io()->text([
      'MCP Server lists them as tool_api__<tool id>, for example tool_api__mcp_create_content.',
      "mcp_tools_policy holds them to MCP Tools' rules there: scopes, read-only mode, write limits, the audit log, a yes before a strong call.",
    ]);
    if (!$gatewayAsked && $made + $already > 60) {
      $this->io()->note(sprintf("%d tools cost a client about %s tokens of tool descriptions on every connection. Map fewer with --read-only, or only the gateway with --gateway (about 660 tokens for all of them).", $made + $already, number_format(($made + $already) * 300)));
    }
    return 0;
  }

}
