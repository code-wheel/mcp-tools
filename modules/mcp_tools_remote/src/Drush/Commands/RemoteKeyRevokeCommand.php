<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Drush\Commands;

use Drupal\mcp_tools_remote\Command\RemoteKeyRevokeCommand as BaseRemoteKeyRevokeCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:remote-key-revoke available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:remote-key-revoke', description: 'Revokes (deletes) an API key by ID.', aliases: ['mcp-tools-remote:key-revoke'])]
final class RemoteKeyRevokeCommand extends BaseRemoteKeyRevokeCommand {

}
