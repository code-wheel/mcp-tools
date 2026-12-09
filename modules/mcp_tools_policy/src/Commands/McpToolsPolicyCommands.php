<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Commands;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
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
  #[CLI\Usage(name: 'drush mcp-tools:bridge', description: 'Serve every enabled MCP Tools tool through MCP Server')]
  #[CLI\Usage(name: 'drush mcp-tools:bridge --read-only', description: 'Serve only the tools that read')]
  public function bridge(array $options = ['read-only' => FALSE, 'remove' => FALSE]): int {
    $storage = $this->entityTypeManager->getStorage('mcp_tool_config');
    $ours = [];
    foreach ($this->toolManager->getDefinitions() as $id => $definition) {
      if ($definition instanceof ToolDefinition && str_starts_with((string) ($definition->getProvider() ?? ''), 'mcp_tools')) {
        $ours[(string) $id] = $definition;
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
    foreach ($skipped as $id) {
      $this->io()->text("Not mapped: $id (a config of that name is there, for another tool).");
    }
    $this->io()->text([
      'MCP Server lists them as tool_api__<tool id>, for example tool_api__mcp_create_content.',
      "mcp_tools_policy holds them to MCP Tools' rules there: scopes, read-only mode, write limits, the audit log, a yes before a strong call.",
    ]);
    if ($made + $already > 60) {
      $this->io()->note(sprintf("%d tools cost a client about %s tokens of tool descriptions on every connection. Map fewer with --read-only, or use MCP Tools' own server in gateway mode (about 660 tokens for all of them).", $made + $already, number_format(($made + $already) * 300)));
    }
    return 0;
  }

}
