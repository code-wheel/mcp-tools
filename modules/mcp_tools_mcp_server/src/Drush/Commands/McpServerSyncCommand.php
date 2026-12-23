<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_mcp_server\Drush\Commands;

use Drupal\mcp_tools_mcp_server\Command\McpServerSyncCommand as BaseMcpServerSyncCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:mcp-server-sync available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:mcp-server-sync', description: 'Sync MCP Tools Tool API plugins into mcp_server tool configs.', aliases: ['mcp-tools:mcp-server:sync'])]
final class McpServerSyncCommand extends BaseMcpServerSyncCommand {

}
