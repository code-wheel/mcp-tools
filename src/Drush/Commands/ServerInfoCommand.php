<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\ServerInfoCommand as BaseServerInfoCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:server-info available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:server-info', description: 'Show details for a single MCP server profile.', aliases: ['mcp-server'])]
final class ServerInfoCommand extends BaseServerInfoCommand {

}
