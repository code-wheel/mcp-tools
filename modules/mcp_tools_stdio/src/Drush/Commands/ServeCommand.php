<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_stdio\Drush\Commands;

use Drupal\mcp_tools_stdio\Command\ServeCommand as BaseServeCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:serve available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:serve', aliases: ['mcp-tools-server', 'mcp-tools:server'], description: 'Start an MCP server over STDIO (for local MCP clients).')]
final class ServeCommand extends BaseServeCommand {

}
