<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

/**
 * Whether an IP address is one of the public internet.
 *
 * A fetch of an address a caller gives must not reach the site's own
 * network. PHP's two filter flags know the private and a few reserved
 * blocks. RFC 6890 lists more, and one of them is in use inside clouds:
 * 100.64.0.0/10 (a metadata service lives at 100.100.100.200).
 */
final class PublicAddress {

  /**
   * IPv4 blocks of RFC 6890 that PHP's filter flags leave out.
   */
  private const MORE_V4 = [
    '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15',
    '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4',
  ];

  /**
   * IPv6 blocks that are not the public internet, or hold an IPv4 address.
   */
  private const MORE_V6 = [
    '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001:db8::/32', '2002::/16', 'ff00::/8',
  ];

  /**
   * Whether the address is a public one.
   */
  public static function is(string $ip): bool {
    $ip = trim($ip, '[]');
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === FALSE) {
      return FALSE;
    }
    $packed = (string) inet_pton($ip);
    foreach (strlen($packed) === 4 ? self::MORE_V4 : self::MORE_V6 as $block) {
      [$net, $bits] = explode('/', $block);
      if (self::within($packed, (string) inet_pton($net), (int) $bits)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether the first bits of two packed addresses are the same.
   */
  private static function within(string $address, string $net, int $bits): bool {
    $bytes = intdiv($bits, 8);
    if (strncmp($address, $net, $bytes) !== 0) {
      return FALSE;
    }
    $rest = $bits % 8;
    if ($rest === 0) {
      return TRUE;
    }
    $mask = 0xFF << (8 - $rest) & 0xFF;
    return (ord($address[$bytes]) & $mask) === (ord($net[$bytes]) & $mask);
  }

}
