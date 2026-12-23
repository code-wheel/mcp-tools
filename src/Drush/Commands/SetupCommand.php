<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Drush\Commands;

use Drupal\mcp_tools\Command\SetupCommand as BaseSetupCommand;
use Drush\Drush;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Makes mcp-tools:setup available to Drush 13 and 14.
 *
 * Drush runs the commands of src/Drush/Commands, not those of core.
 */
#[AsCommand(name: 'mcp-tools:setup', description: 'One step from a fresh site to a connected assistant.', aliases: ['mcp-setup'])]
final class SetupCommand extends BaseSetupCommand {

  /**
   * Where drush was started: it changes to the web root before a command.
   */
  protected function startFolder(): string {
    try {
      return (string) Drush::config()->cwd();
    }
    catch (\Throwable) {
      return parent::startFolder();
    }
  }

}
