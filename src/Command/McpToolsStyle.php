<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The output style of MCP Tools' commands: Drush's own, under dr too.
 *
 * Success goes to stderr, so it never mixes with what a command prints for
 * a pipe, and a warning is marked with "!", as the commands printed when
 * they were Drush commands.
 */
final class McpToolsStyle extends SymfonyStyle {

  /**
   * {@inheritdoc}
   */
  public function success(string|array $message): void {
    $this->getErrorStyle()->success($message);
  }

  /**
   * {@inheritdoc}
   */
  public function warning(string|array $message): void {
    $this->block($message, 'WARNING', 'fg=black;bg=yellow', ' ! ', TRUE);
  }

}
