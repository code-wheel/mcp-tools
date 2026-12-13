<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\mcp_tools\Tool\GatewayToolInterface;
use Drupal\tool\Tool\ToolDefinition;

/**
 * Which other modules' tools a server offers.
 *
 * MCP Tools' own tools are always offered. Another module's are offered
 * by a server that offers all tools (the HTTP endpoint's "Expose all Tool
 * API tools", a profile's include_all_tools, --all-tools on STDIO), and
 * then only for the modules the site chose (access.other_modules). A site
 * that never chose gets every module's, as before the choice was there.
 */
final class OtherModules {

  /**
   * Whether a server offers this tool.
   */
  public static function offered(ToolDefinition $definition, bool $includeAllTools, string $ownPrefix = 'mcp_tools'): bool {
    // The gateway's tools for MCP Server: not where the gateway is there
    // already, and not among the tools they reach.
    $class = $definition->getClass();
    if (is_string($class) && is_a($class, GatewayToolInterface::class, TRUE)) {
      return FALSE;
    }
    $provider = $definition->getProvider() ?? '';
    if (is_string($provider) && self::isOwn($provider, $ownPrefix)) {
      return TRUE;
    }
    if (!$includeAllTools) {
      return FALSE;
    }
    $chosen = self::chosen();
    return $chosen === NULL || in_array((string) $provider, $chosen, TRUE);
  }

  /**
   * Whether a module is part of MCP Tools: its name and its folder.
   *
   * A name alone could be anyone's: a module of another project named
   * mcp_tools_something was offered as ours, and the site's choice of other
   * modules could not reach it (review of beta34, 2026-11-28).
   */
  public static function isOwn(string $provider, string $ownPrefix = 'mcp_tools'): bool {
    if (!str_starts_with($provider, $ownPrefix)) {
      return FALSE;
    }
    if ($provider === 'mcp_tools' || !\Drupal::hasContainer() || !\Drupal::hasService('extension.list.module')) {
      return TRUE;
    }
    $modules = \Drupal::service('extension.list.module');
    if (!$modules->exists($provider) || !$modules->exists('mcp_tools')) {
      return TRUE;
    }
    return str_starts_with($modules->getPath($provider) . '/', $modules->getPath('mcp_tools') . '/');
  }

  /**
   * The modules whose tools the site offers, or NULL when it never chose.
   *
   * @return string[]|null
   *   Module machine names.
   */
  public static function chosen(): ?array {
    if (!\Drupal::hasContainer()) {
      return NULL;
    }
    $list = \Drupal::config('mcp_tools.settings')->get('access.other_modules');
    return is_array($list) ? array_values(array_map('strval', $list)) : NULL;
  }

  /**
   * The other modules that provide tools, with how many each.
   *
   * @return array<string, int>
   *   Tool counts by module machine name.
   */
  public static function providers(PluginManagerInterface $toolManager, string $ownPrefix = 'mcp_tools'): array {
    $counts = [];
    foreach ($toolManager->getDefinitions() as $definition) {
      $provider = $definition instanceof ToolDefinition ? (string) ($definition->getProvider() ?? '') : '';
      if ($provider !== '' && !self::isOwn($provider, $ownPrefix)) {
        $counts[$provider] = ($counts[$provider] ?? 0) + 1;
      }
    }
    ksort($counts);
    return $counts;
  }

}
