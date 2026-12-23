<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Drush\Commands;

use Drupal\mcp_tools_remote\Command\RemoteKeyCreateCommand as BaseRemoteKeyCreateCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:remote-key-create available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:remote-key-create', description: 'Creates a new API key for the remote endpoint.', aliases: ['mcp-tools-remote:key-create'])]
final class RemoteKeyCreateCommand extends BaseRemoteKeyCreateCommand {

}
