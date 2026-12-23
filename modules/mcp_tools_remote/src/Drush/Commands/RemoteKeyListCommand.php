<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Drush\Commands;

use Drupal\mcp_tools_remote\Command\RemoteKeyListCommand as BaseRemoteKeyListCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:remote-key-list available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:remote-key-list', description: 'Lists existing API keys (redacted).', aliases: ['mcp-tools-remote:key-list'])]
final class RemoteKeyListCommand extends BaseRemoteKeyListCommand {

}
