<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Composer\InstalledVersions;

/**
 * Generates MCP client configuration JSON for AI editors.
 *
 * Detects DDEV, Lando, or bare-metal environments and builds the
 * appropriate mcpServers config array.
 */
class ClientConfigGenerator {

  /**
   * Build MCP client configuration for the detected environment.
   *
   * @param string $drupalRoot
   *   Absolute path to the Drupal web root.
   * @param bool $isDdev
   *   Whether the environment is DDEV.
   * @param bool $isLando
   *   Whether the environment is Lando.
   * @param string $scope
   *   Comma-separated scopes (e.g. "read,write").
   * @param string $uid
   *   Drupal user ID for tool execution.
   * @param string|null $vendorDir
   *   Absolute path to Composer's vendor folder. On a site built from
   *   drupal/recommended-project it is beside the web root, not inside it.
   *   NULL assumes it is inside the web root.
   * @param string $console
   *   The command that runs a module's commands on this site: "drush", or
   *   "dr" (see consoleOf()).
   *
   * @return array<string, mixed>
   *   The mcpServers configuration array.
   */
  public function buildConfig(string $drupalRoot, bool $isDdev, bool $isLando, string $scope = 'read,write', string $uid = '1', ?string $vendorDir = NULL, string $console = 'drush'): array {
    if ($isDdev) {
      return $this->buildDdevConfig($drupalRoot, $scope, $uid, $vendorDir, $console);
    }

    if ($isLando) {
      return $this->buildLandoConfig($drupalRoot, $scope, $uid, $vendorDir, $console);
    }

    return $this->buildBareMetalConfig($drupalRoot, $scope, $uid, $vendorDir, $console);
  }

  /**
   * The command that runs a module's commands on this site.
   *
   * @param string $vendorDir
   *   Absolute path to Composer's vendor folder.
   *
   * @return string
   *   "drush" or "dr".
   */
  public static function consoleOf(string $vendorDir): string {
    $drush = InstalledVersions::isInstalled('drush/drush') ? InstalledVersions::getVersion('drush/drush') : NULL;
    return self::consoleFor($drush, is_file($vendorDir . '/bin/dr'));
  }

  /**
   * The command for a version of Drush.
   *
   * From Drush 15 on, vendor/bin/drush only says to call core's dr, and
   * exits 1: a client that starts it gets no server.
   *
   * @param string|null $drush
   *   Drush's version as Composer normalizes it, or NULL without Drush.
   * @param bool $hasDr
   *   Whether core's vendor/bin/dr is there.
   *
   * @return string
   *   "drush" or "dr".
   */
  public static function consoleFor(?string $drush, bool $hasDr): string {
    return $hasDr && ($drush === NULL || (int) $drush >= 15) ? 'dr' : 'drush';
  }

  /**
   * A client entry that starts drush, for a site where only dr runs.
   *
   * Changes only an entry of the forms this class writes, with options dr
   * and the server know. Drush's --uri becomes dr's --url. Any other entry
   * is the user's own, and NULL says it was not understood.
   *
   * @param \stdClass $entry
   *   The entry as read from the client's config.
   * @param string $vendorDir
   *   Absolute path to Composer's vendor folder.
   *
   * @return bool|null
   *   TRUE when the entry was changed, FALSE when it does not start drush,
   *   NULL when it does in a way that is left alone.
   */
  public static function moveToDr(\stdClass $entry, string $vendorDir): ?bool {
    $command = $entry->command ?? NULL;
    $args = is_array($entry->args ?? NULL) ? $entry->args : [];
    $wrapped = ['ddev' => ['exec', 'dr'], 'lando' => ['php', 'vendor/bin/dr']];
    $known = NULL;
    if ($command === $vendorDir . '/bin/drush') {
      $known = self::argsForDr($args, $entry);
      if ($known !== NULL) {
        $entry->command = $vendorDir . '/bin/dr';
      }
    }
    elseif (is_string($command) && isset($wrapped[$command]) && ($args[0] ?? NULL) === 'drush') {
      $known = self::argsForDr(array_slice($args, 1), $entry);
      $known = $known === NULL ? NULL : [...$wrapped[$command], ...$known];
    }
    if ($known !== NULL) {
      $entry->args = $known;
      return TRUE;
    }
    foreach ([$command, ...$args] as $part) {
      if (is_string($part) && preg_match('~(^|[\\\\/\s])drush(\.(php|bat|phar))?(\s|$)~i', $part)) {
        return NULL;
      }
    }
    return FALSE;
  }

  /**
   * The arguments of drush as dr takes them, or NULL when one is not known.
   *
   * Dr stops at an option it does not have (--root, --uri, -l, -y).
   *
   * @param array $args
   *   What follows drush in the entry.
   * @param \stdClass $entry
   *   The entry, for its environment: dr does not read Drush's variables.
   *
   * @return array|null
   *   The arguments.
   */
  private static function argsForDr(array $args, \stdClass $entry): ?array {
    foreach (array_keys((array) ($entry->env ?? [])) as $name) {
      if (str_starts_with((string) $name, 'DRUSH_')) {
        return NULL;
      }
    }
    $out = [];
    foreach ($args as $arg) {
      if (!is_string($arg)) {
        return NULL;
      }
      if (str_starts_with($arg, '--uri=')) {
        $arg = '--url=' . substr($arg, 6);
      }
      if (str_starts_with($arg, '-') && !preg_match('~^(--(server|scope|uid|all-tools|gateway|grow|url|quiet|verbose|no-interaction)(=.*)?|-q|-n|-v{1,3})$~', $arg)) {
        return NULL;
      }
      $out[] = $arg;
    }
    return $out;
  }

  /**
   * Build config for a DDEV environment.
   */
  private function buildDdevConfig(string $drupalRoot, string $scope, string $uid, ?string $vendorDir, string $console): array {
    return [
      'mcpServers' => [
        'drupal' => [
          'command' => 'ddev',
          // "ddev drush" runs the drush file; dr has no command of its own.
          'args' => $this->buildArgs($console === 'dr' ? ['exec', 'dr'] : ['drush'], $scope, $uid),
          'cwd' => $this->resolveProjectRoot($drupalRoot, $vendorDir),
        ],
      ],
    ];
  }

  /**
   * Build config for a Lando environment.
   */
  private function buildLandoConfig(string $drupalRoot, string $scope, string $uid, ?string $vendorDir, string $console): array {
    return [
      'mcpServers' => [
        'drupal' => [
          'command' => 'lando',
          'args' => $this->buildArgs($console === 'dr' ? ['php', 'vendor/bin/dr'] : ['drush'], $scope, $uid),
          'cwd' => $this->resolveProjectRoot($drupalRoot, $vendorDir),
        ],
      ],
    ];
  }

  /**
   * Build config for a bare-metal / native environment.
   */
  private function buildBareMetalConfig(string $drupalRoot, string $scope, string $uid, ?string $vendorDir, string $console): array {
    $path = ($vendorDir ?? $drupalRoot . '/vendor') . '/bin/' . $console;
    return [
      'mcpServers' => [
        'drupal' => [
          'command' => $path,
          'args' => [
            'mcp-tools:serve',
            '--quiet',
            "--uid={$uid}",
            "--scope={$scope}",
          ],
          'cwd' => $drupalRoot,
        ],
      ],
    ];
  }

  /**
   * Build the args array for DDEV/Lando wrappers.
   *
   * @param string[] $console
   *   What the wrapper runs, before the command's name.
   * @param string $scope
   *   Comma-separated scopes.
   * @param string $uid
   *   Drupal user ID.
   *
   * @return string[]
   *   The result.
   */
  private function buildArgs(array $console, string $scope, string $uid): array {
    return [
      ...$console,
      'mcp-tools:serve',
      '--quiet',
      "--uid={$uid}",
      "--scope={$scope}",
    ];
  }

  /**
   * Resolve the project root from the Drupal web root.
   *
   * For DDEV/Lando the project root is typically one level above the
   * Drupal web root (e.g. web/ or docroot/). If the Drupal root itself
   * is the project root, return it directly. The folder that holds vendor/
   * is the project root when it is known.
   */
  private function resolveProjectRoot(string $drupalRoot, ?string $vendorDir = NULL): string {
    if ($vendorDir !== NULL) {
      return dirname($vendorDir);
    }
    $projectRoot = dirname($drupalRoot);
    if (basename($drupalRoot) === $drupalRoot) {
      $projectRoot = $drupalRoot;
    }
    return $projectRoot;
  }

}
