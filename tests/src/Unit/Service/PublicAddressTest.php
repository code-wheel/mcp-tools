<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\CoversClass;
use Drupal\mcp_tools\Service\PublicAddress;
use Drupal\Tests\UnitTestCase;

/**
 * An address of the site's own network is not a public one.
 */
#[Group('mcp_tools')]
#[CoversClass(PublicAddress::class)]
final class PublicAddressTest extends UnitTestCase {

  /**
   * Addresses a fetch must not reach.
   */
  public function testInnerAddressesAreNotPublic(): void {
    $inner = [
      '127.0.0.1', '10.1.2.3', '172.16.0.1', '192.168.1.1', '169.254.169.254', '0.0.0.0',
      // Shared address space: a cloud's metadata service lives here.
      '100.100.100.200', '100.64.0.1', '100.127.255.254',
      '192.0.0.8', '192.0.2.1', '198.18.0.1', '198.19.255.254', '198.51.100.7', '203.0.113.9', '224.0.0.1', '255.255.255.255',
      '::1', '::', 'fe80::1', 'fc00::1', 'fd12:3456::1', '::ffff:127.0.0.1', '::ffff:10.0.0.1',
      // IPv6 that carries an IPv4 address, documentation and multicast.
      '64:ff9b::7f00:1', '2002:7f00:1::1', '2001:db8::1', '2001::1', 'ff02::1', '[::1]',
      'not an address', '',
    ];
    foreach ($inner as $ip) {
      $this->assertFalse(PublicAddress::is($ip), "$ip was taken for a public address.");
    }
  }

  /**
   * Addresses of the public internet, also just outside a refused block.
   */
  public function testPublicAddressesArePublic(): void {
    foreach (['93.184.216.34', '8.8.8.8', '100.63.255.255', '100.128.0.1', '198.17.255.255', '198.20.0.1', '223.255.255.254', '2606:4700:4700::1111', '2a00:1450:4001::64'] as $ip) {
      $this->assertTrue(PublicAddress::is($ip), "$ip was refused.");
    }
  }

}
