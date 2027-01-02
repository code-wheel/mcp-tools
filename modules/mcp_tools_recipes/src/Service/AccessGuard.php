<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Service;

/**
 * Holds while a recipe runs that no person was asked about.
 *
 * RecipeAccess reads what a recipe does before it runs. It cannot read what
 * the code of another module's config action or event subscriber does. So
 * while such a recipe runs, a role that gets other permissions, an account
 * that gets other roles and an OAuth client are not saved (RecipesHooks).
 *
 * Static: applying a recipe can rebuild the container, and with it every
 * service.
 */
final class AccessGuard {

  /**
   * Whether such a recipe is running.
   */
  private static bool $holds = FALSE;

  /**
   * Runs something under the guard.
   */
  public static function during(callable $run): mixed {
    $before = self::$holds;
    self::$holds = TRUE;
    try {
      return $run();
    }
    finally {
      self::$holds = $before;
    }
  }

  /**
   * Whether the guard holds.
   */
  public static function holds(): bool {
    return self::$holds;
  }

}
