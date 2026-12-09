<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;

/**
 * The scope names a client may ask for.
 *
 * The protected resource document gives them as scopes_supported, and a 401
 * as its scope (MCP's authorization spec asks for both).
 */
final class ScopeNames {

  /**
   * The names the site mapped, and those of clients known by a document.
   *
   * @return string[]
   *   The names, each once.
   */
  public static function supported(ConfigFactoryInterface $configFactory, ?CimdClients $cimdClients): array {
    $mapped = (array) ($configFactory->get('mcp_tools_oauth.settings')->get('scopes') ?? []);
    // The scopes a client known by its document may ask for are named too:
    // such a client learns them here.
    $names = $cimdClients?->enabled() ? $cimdClients->scopes() : [];
    foreach ($mapped as $list) {
      foreach ((array) $list as $name) {
        $names[] = (string) $name;
      }
    }
    return array_values(array_unique($names));
  }

}
