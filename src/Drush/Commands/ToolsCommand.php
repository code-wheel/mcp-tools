<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\ToolsCommand as BaseToolsCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:tools available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:tools', description: 'List all available MCP tools.', aliases: ['mcp-tools'])]
final class ToolsCommand extends BaseToolsCommand {

}
