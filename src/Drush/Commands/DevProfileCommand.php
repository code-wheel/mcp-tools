<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\DevProfileCommand as BaseDevProfileCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:dev-profile available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:dev-profile', description: 'Apply development profile: enable core submodules and set development mode.', aliases: ['mcp-dev'])]
final class DevProfileCommand extends BaseDevProfileCommand {

}
