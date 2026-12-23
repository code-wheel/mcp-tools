<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\ServersCommand as BaseServersCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:servers available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:servers', description: 'List configured MCP server profiles.', aliases: ['mcp-servers'])]
final class ServersCommand extends BaseServersCommand {

}
