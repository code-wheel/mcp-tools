<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Access;

/**
 * Whether a line of the IP list is an address or a range.
 *
 * The validator the list goes to reads "10.0.0.0/" as 0 bits, which is every
 * address, and throws on "/33". A line is checked before it is saved and
 * before it is used.
 */
final class AllowedIpLine {

  /**
   * An IPv4 or IPv6 address, alone or with its bits (0-32, 0-128).
   */
  public static function isValid(string $line): bool {
    [$address, $bits] = explode('/', $line, 2) + [1 => NULL];
    if (filter_var($address, FILTER_VALIDATE_IP) === FALSE) {
      return FALSE;
    }
    return $bits === NULL || (ctype_digit($bits) && (int) $bits <= (str_contains($address, ':') ? 128 : 32));
  }

}
