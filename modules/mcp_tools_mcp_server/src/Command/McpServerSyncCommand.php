<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_mcp_server\Command;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_server\Entity\McpToolConfig;
use Drupal\mcp_tools\Command\McpToolsCommandBase;
use Drupal\mcp_tools\Command\McpToolsStyle;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sync MCP Tools Tool API plugins into mcp_server tool configs.
 *
 * MCP Server's tool manager may be missing (MCP Server 2.x, or none): core
 * builds this command with every site's container, so the site must not
 * fail to build for it. The command then says it cannot sync.
 */
#[AsCommand(name: 'mcp-tools:mcp-server-sync', description: 'Sync MCP Tools Tool API plugins into mcp_server tool configs.', aliases: ['mcp-tools:mcp-server:sync'])]
class McpServerSyncCommand extends McpToolsCommandBase {

  private const MCP_SERVER_TOOL_PLUGIN_ID = 'tool_api';

  public function __construct(
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly PluginManagerInterface $toolManager,
    #[Autowire(service: 'entity_type.manager')]
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'plugin.manager.mcp_server.tool')]
    protected readonly ?PluginManagerInterface $mcpServerToolManager = NULL,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('enable', NULL, InputOption::VALUE_NONE, 'Enable all synced tool configs');
    $this->addOption('enable-read', NULL, InputOption::VALUE_NONE, 'Enable only read tools (does not disable others)');
    $this->addOption('auth-mode', NULL, InputOption::VALUE_OPTIONAL, 'Authentication mode for newly created configs: required|optional|disabled (default: required)', 'required');
    $this->addOption('update-existing', NULL, InputOption::VALUE_NONE, 'Update tool_id and label for existing configs (does not change scopes)');
    $this->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'Show what would change without writing config');
    $this->setHelp(self::examples(['mcp-tools:mcp-server-sync' => 'Create/update MCP Server tool configs for MCP Tools']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $this->sync($input->getOptions(), $this->io($input, $output));
    return self::SUCCESS;
  }

  /**
   * Creates and updates the tool configs.
   *
   * @param array<string, mixed> $options
   *   The command's options.
   * @param \Drupal\mcp_tools\Command\McpToolsStyle $io
   *   The style to print with.
   */
  protected function sync(array $options, McpToolsStyle $io): void {
    if (!$this->mcpServerToolManager?->hasDefinition(self::MCP_SERVER_TOOL_PLUGIN_ID)) {
      $io->error('mcp_server tool plugin "tool_api" not found; cannot sync.');
      return;
    }

    if (!class_exists(McpToolConfig::class)) {
      $io->error('Missing dependency: drupal/mcp_server.');
      return;
    }

    $authMode = (string) ($options['auth-mode'] ?? 'required');
    if (!in_array($authMode, ['required', 'optional', 'disabled'], TRUE)) {
      $io->error('Invalid --auth-mode. Use: required|optional|disabled.');
      return;
    }

    $enableAll = (bool) ($options['enable'] ?? FALSE);
    $enableRead = (bool) ($options['enable-read'] ?? FALSE);
    $updateExisting = (bool) ($options['update-existing'] ?? FALSE);
    $dryRun = (bool) ($options['dry-run'] ?? FALSE);

    $storage = $this->entityTypeManager->getStorage('mcp_tool_config');

    $definitions = $this->toolManager->getDefinitions();
    $discovered = 0;
    $created = 0;
    $updated = 0;
    $enabled = 0;

    foreach ($definitions as $pluginId => $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }

      $provider = $definition->getProvider() ?? '';
      if (!is_string($provider) || !str_starts_with($provider, 'mcp_tools')) {
        continue;
      }

      $discovered++;

      $configId = self::toMachineName((string) $pluginId);
      $toolId = self::MCP_SERVER_TOOL_PLUGIN_ID . ':' . str_replace(':', '___', (string) $pluginId);
      $label = (string) $definition->getLabel();

      $shouldEnable = $enableAll
        || ($enableRead && (($definition->getOperation() ?? ToolOperation::Transform) === ToolOperation::Read));

      /** @var \Drupal\mcp_server\Entity\McpToolConfig|null $config */
      $config = $storage->load($configId);

      if ($config) {
        $changed = FALSE;

        if ($updateExisting) {
          if ($config->getToolId() !== $toolId) {
            $config->set('tool_id', $toolId);
            $changed = TRUE;
          }
          if ($config->label() !== $label) {
            $config->set('mcp_tool_name', $label);
            $changed = TRUE;
          }
        }

        if ($shouldEnable && !$config->status()) {
          $config->setStatus(TRUE);
          $enabled++;
          $changed = TRUE;
        }

        if ($changed) {
          if (!$dryRun) {
            $config->save();
          }
          $updated++;
        }

        continue;
      }

      $values = [
        'id' => $configId,
        'mcp_tool_name' => $label,
        'tool_id' => $toolId,
        'description' => NULL,
        'status' => $shouldEnable,
        'authentication_mode' => $authMode,
        'scopes' => [],
      ];

      if (!$dryRun) {
        $storage->create($values)->save();
      }

      $created++;
      if ($shouldEnable) {
        $enabled++;
      }
    }

    $io->title('MCP Server Sync');
    $io->listing([
      "Discovered MCP Tools Tool API plugins: {$discovered}",
      "Created MCP Server tool configs: {$created}",
      "Updated MCP Server tool configs: {$updated}",
      "Enabled tool configs: {$enabled}",
      $dryRun ? 'Dry run: no config was written.' : 'Done.',
    ]);
  }

  /**
   * Converts an arbitrary string to a machine-safe config entity ID.
   */
  private static function toMachineName(string $value): string {
    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? '';
    $value = trim($value, '_');
    return $value !== '' ? $value : 'mcp_tool';
  }

}
