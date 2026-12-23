<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_policy\Drush\Commands;

use Drupal\mcp_tools_policy\Command\BridgeCommand as BaseBridgeCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:bridge available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:bridge', description: "Maps the site's MCP Tools tools into MCP Server's Tool Bridge.", aliases: ['mcp-bridge'])]
final class BridgeCommand extends BaseBridgeCommand {

}
