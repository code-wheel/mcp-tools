<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Drush\Commands;

use Drupal\mcp_tools_remote\Command\RemoteSetupCommand as BaseRemoteSetupCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:remote-setup available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:remote-setup', description: 'Sets up a dedicated execution user and role.', aliases: ['mcp-tools-remote:setup'])]
final class RemoteSetupCommand extends BaseRemoteSetupCommand {

}
