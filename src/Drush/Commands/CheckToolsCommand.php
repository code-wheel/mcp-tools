<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\CheckToolsCommand as BaseCheckToolsCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:check-tools available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:check-tools', description: "What a model needs that a module's Tool API tools lack.", aliases: ['mcp-check-tools'])]
final class CheckToolsCommand extends BaseCheckToolsCommand {

}
