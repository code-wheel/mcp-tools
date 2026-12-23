<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\StatusCommand as BaseStatusCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:status available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:status', description: 'Show MCP Tools status and configuration.', aliases: ['mcp-status'])]
final class StatusCommand extends BaseStatusCommand {

}
