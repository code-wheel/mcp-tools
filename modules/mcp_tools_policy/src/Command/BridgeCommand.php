<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Command;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Command\McpToolsCommandBase;
use Drupal\mcp_tools\Command\McpToolsStyle;
use Drupal\mcp_tools\Tool\GatewayToolInterface;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Maps the site's MCP Tools tools into MCP Server's Tool Bridge.
 */
#[AsCommand(name: 'mcp-tools:bridge', description: "Maps the site's MCP Tools tools into MCP Server's Tool Bridge.", aliases: ['mcp-bridge'])]
class BridgeCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'entity_type.manager')]
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly PluginManagerInterface $toolManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('read-only', NULL, InputOption::VALUE_NONE, 'Map only the tools that read');
    $this->addOption('remove', NULL, InputOption::VALUE_NONE, "Take away MCP Tools' mappings (and only those)");
    $this->addOption('gateway', NULL, InputOption::VALUE_NONE, "Map only the gateway's three tools (find, describe, run), which reach every tool");
    $this->setHelp(self::examples([
      'mcp-tools:bridge' => 'Serve every enabled MCP Tools tool through MCP Server',
      'mcp-tools:bridge --read-only' => 'Serve only the tools that read',
      'mcp-tools:bridge --gateway' => 'Serve the gateway: every tool through three, for about 660 tokens',
    ], "Tool Bridge serves a Tool API tool once it has a config of its own (a form per tool). This makes one for each tool of an enabled MCP Tools module; mcp_tools_policy holds them to MCP Tools' rules on MCP Server. Another module's mappings are never touched."));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    return $this->bridge($input->getOptions(), $this->io($input, $output));
  }

  /**
   * Maps the tools, or takes the mappings away.
   *
   * @param array<string, mixed> $options
   *   The command's options.
   * @param \Drupal\mcp_tools\Command\McpToolsStyle $io
   *   The style to print with.
   *
   * @return int
   *   The exit code.
   */
  protected function bridge(array $options, McpToolsStyle $io): int {
    $gatewayAsked = !empty($options['gateway']);
    if ($gatewayAsked && !empty($options['read-only']) && empty($options['remove'])) {
      $io->error("--read-only picks the tools that read, one by one, and would leave out the gateway's run. With --gateway, what run may do is what the connection may do: give MCP Server's connections only the read scope (Default scopes, in MCP Tools' settings). Nothing was mapped.");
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
      $io->success(sprintf('Took away %d MCP Tools mappings from Tool Bridge. Mappings of other modules stay.', $gone));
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

    $io->success(sprintf('Mapped %d MCP Tools tools into Tool Bridge%s.', $made, $already ? " ($already were mapped already)" : ''));
    if ($gatewayAsked) {
      $io->text("Clients see them as tool_api__mcp_gateway_find, tool_api__mcp_gateway_describe and tool_api__mcp_gateway_run. Each tool that is run keeps its own rules and permission; a user needs 'Use the MCP Tools gateway on MCP Server' to call the three.");
      $still = count(array_intersect_key($existing, $oneByOne));
      if ($still > 0) {
        $io->note(sprintf("%d MCP Tools tools are still mapped one by one, and a client is sent each of them too (about %s tokens). For the gateway alone: drush mcp-tools:bridge --remove, then drush mcp-tools:bridge --gateway.", $still, number_format($still * 300)));
      }
    }
    foreach ($skipped as $id) {
      $io->text("Not mapped: $id (a config of that name is there, for another tool).");
    }
    $io->text([
      'MCP Server lists them as tool_api__<tool id>, for example tool_api__mcp_create_content.',
      "mcp_tools_policy holds them to MCP Tools' rules there: scopes, read-only mode, write limits, the audit log, a yes before a strong call.",
    ]);
    if (!$gatewayAsked && $made + $already > 60) {
      $io->note(sprintf("%d tools cost a client about %s tokens of tool descriptions on every connection. Map fewer with --read-only, or only the gateway with --gateway (about 660 tokens for all of them).", $made + $already, number_format(($made + $already) * 300)));
    }
    return 0;
  }

}
