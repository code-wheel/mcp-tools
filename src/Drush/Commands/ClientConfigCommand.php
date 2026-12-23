<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\ClientConfigCommand as BaseClientConfigCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:client-config available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:client-config', description: 'Generate MCP client configuration JSON for AI editors.', aliases: ['mcp-client-config'])]
final class ClientConfigCommand extends BaseClientConfigCommand {

}
