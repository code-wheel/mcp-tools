<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Tool;

/**
 * A destructive tool with a dry run: a dry run call needs no yes.
 *
 * A tool that says it is destructive is run only after a person said yes,
 * where the site insists. A dry run writes nothing, so it is let through
 * without a question on every way in: our server, ToolPolicy, and a caller
 * that is not a person. The tool stays destructive in the tool list.
 */
interface DryRunInterface {

  /**
   * Whether these arguments make a dry run, which writes nothing.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   *
   * @return bool
   *   TRUE only when the call writes nothing.
   */
  public static function isDryRun(array $arguments): bool;

}
