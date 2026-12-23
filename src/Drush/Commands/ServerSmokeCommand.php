<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\ServerSmokeCommand as BaseServerSmokeCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:server-smoke available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:server-smoke', description: 'Smoke-test server configuration and dependencies.', aliases: ['mcp-smoke'])]
final class ServerSmokeCommand extends BaseServerSmokeCommand {

}
