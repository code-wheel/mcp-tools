<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Symfony\Component\Routing\Route;

/**
 * The routes of Drupal that a path is, for tools that would take a path.
 *
 * A view's page at /user/login took the sign-in page; a redirect from it
 * sent every sign-in to another site (audit of 1.0.0-beta43).
 */
final class RoutesAtPath {

  /**
   * The routes that answer this path, by name.
   *
   * @param string $path
   *   A path, with or without its leading slash. A part that starts with
   *   "%" (a view's placeholder) is taken as any value.
   *
   * @return array<string, \Symfony\Component\Routing\Route>
   *   The routes, by name.
   */
  public static function routes(string $path): array {
    if (!\Drupal::hasService('router.route_provider')) {
      return [];
    }
    // Drupal matches paths without regard to case, and Redirect keeps its
    // sources in lower case: "User/Login" is the sign-in page.
    $parts = explode('/', mb_strtolower(trim(explode('?', $path)[0], '/')));
    $probe = '/' . implode('/', array_map(static fn(string $part): string => str_starts_with($part, '%') ? '1' : $part, $parts));
    try {
      $candidates = \Drupal::service('router.route_provider')->getRoutesByPattern($probe)->all();
    }
    catch (\Throwable) {
      return [];
    }
    return array_filter($candidates, static function (Route $route) use ($probe): bool {
      try {
        return preg_match($route->compile()->getRegex() . 'i', $probe) === 1;
      }
      catch (\Throwable) {
        return FALSE;
      }
    });
  }

  /**
   * The routes at this path that are signing in, accounts or admin pages.
   *
   * The user module's routes, routes under /user/ and /oauth/ (Simple
   * OAuth's sign-in), and admin routes.
   *
   * @param string $path
   *   The path.
   *
   * @return string[]
   *   Their names.
   */
  public static function guarded(string $path): array {
    $guarded = [];
    foreach (self::routes($path) as $name => $route) {
      $at = $route->getPath();
      $under = static fn(string $base): bool => $at === $base || str_starts_with($at, $base . '/');
      if (str_starts_with((string) $name, 'user.') || $route->getOption('_admin_route')
        || $under('/admin') || $under('/user') || $under('/oauth')) {
        $guarded[] = (string) $name;
      }
    }
    return $guarded;
  }

  /**
   * The refusal for a path a tool may not take, or NULL.
   *
   * @param string $path
   *   The path.
   * @param string $doing
   *   What the tool would do, as "redirect from".
   */
  public static function refusal(string $path, string $doing): ?array {
    $guarded = self::guarded($path);
    if ($guarded === []) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => sprintf("Not done: '/%s' is Drupal's own page (%s), for signing in, accounts or administration. A tool does not %s it; a person does that on the site.", trim($path, '/'), implode(', ', $guarded), $doing),
      'code' => 'ACCESS_DENIED',
    ];
  }

}
