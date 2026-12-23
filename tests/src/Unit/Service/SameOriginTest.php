<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\CoversClass;
use Drupal\mcp_tools\Service\SameOrigin;
use Drupal\Tests\UnitTestCase;

/**
 * An Origin is this site by host and port, as the browser sent them.
 */
#[Group('mcp_tools')]
#[CoversClass(SameOrigin::class)]
final class SameOriginTest extends UnitTestCase {

  /**
   * Origins and Host headers that are one site, and ones that are not.
   */
  public function testHostAndPort(): void {
    $same = [
      ['https://example.com', 'example.com'],
      ['http://example.com', 'example.com'],
      ['HTTPS://Example.COM', 'example.com'],
      ['https://example.com:443', 'example.com'],
      ['https://example.com', 'example.com:443'],
      ['http://localhost:8080', 'localhost:8080'],
      ['http://[::1]:3000', '[::1]:3000'],
    ];
    foreach ($same as [$origin, $host]) {
      $this->assertTrue(SameOrigin::is($origin, $host), "$origin was not taken for $host.");
    }
    $other = [
      ['https://example.com:8443', 'example.com'],
      ['http://localhost:9999', 'localhost:8080'],
      ['http://localhost', 'localhost:8080'],
      ['https://evil.example', 'example.com'],
      ['https://example.com.evil.example', 'example.com'],
      ['null', 'example.com'],
      ['', 'example.com'],
      ['https://example.com', ''],
    ];
    foreach ($other as [$origin, $host]) {
      $this->assertFalse(SameOrigin::is($origin, $host), "$origin was taken for $host.");
    }
  }

}
