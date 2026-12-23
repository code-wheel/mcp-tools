<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\ResetLimitsCommand as BaseResetLimitsCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp:reset-limits available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp:reset-limits', description: 'Reset rate limits for the current client.', aliases: ['mcp-reset'])]
final class ResetLimitsCommand extends BaseResetLimitsCommand {

}
