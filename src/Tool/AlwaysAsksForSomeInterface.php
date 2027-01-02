<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Tool;

/**
 * A tool with some calls that need a person's yes on every site.
 *
 * AlwaysAsksInterface is for a tool where every call that asks is such a
 * call. This one is for a tool that asks about more than that: for the rest
 * the site's setting decides where nobody can be asked
 * (access.confirm_destructive_tools). Applying a recipe is such a call while
 * a person has not switched that off for the site.
 */
interface AlwaysAsksForSomeInterface extends AsksFirstInterface {

  /**
   * Whether this call runs only after a yes, whatever the site has set.
   *
   * Where it says TRUE, reasonToAsk() gives a reason.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   */
  public function alwaysAsks(array $arguments): bool;

}
