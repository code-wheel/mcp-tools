<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Extension;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * The base module and every submodule show as one group on the Extend page.
 *
 * They were split over "AI", "MCP" and "MCP Tools", so a site builder
 * looked in three places, and two names broke the "MCP Tools - X" pattern.
 */
#[Group('mcp_tools')]
final class ModuleInfoTest extends UnitTestCase {

  public function testOnePackageAndOneNamePattern(): void {
    $root = dirname(__DIR__, 4);
    $files = array_merge(["$root/mcp_tools.info.yml"], glob("$root/modules/*/*.info.yml") ?: []);
    $this->assertGreaterThan(30, count($files));
    foreach ($files as $file) {
      $info = Yaml::decode((string) file_get_contents($file));
      $this->assertSame('MCP Tools', $info['package'] ?? NULL, basename($file) . ' is in another package.');
      if (basename($file) !== 'mcp_tools.info.yml') {
        $this->assertMatchesRegularExpression('/^MCP Tools - \S/', (string) $info['name'], basename($file) . ' is not named "MCP Tools - X".');
      }
    }
  }

  /**
   * The MCP Server 1.x bridge is deprecated; every other submodule is not.
   *
   * His decision for 1.0.0 (2026-12-06): mcp_tools_mcp_server, which works
   * only with MCP Server 1.x (never released, no Drupal 12), is marked
   * deprecated, pointing to MCP Server 2.x and its Tool Bridge. It still
   * ships and works: its README promises it stays while that bridge is
   * pre-release, and it goes one release after the bridge is stable.
   */
  public function testTheMcpServerOneBridgeIsDeprecatedAndNothingElse(): void {
    $root = dirname(__DIR__, 4);
    $bridge = Yaml::decode((string) file_get_contents("$root/modules/mcp_tools_mcp_server/mcp_tools_mcp_server.info.yml"));
    $this->assertSame('deprecated', $bridge['lifecycle'] ?? NULL);
    $this->assertStringStartsWith('https://', (string) ($bridge['lifecycle_link'] ?? ''), 'Drupal needs a link that says why it is deprecated.');
    $this->assertStringContainsString('stays', (string) file_get_contents("$root/modules/mcp_tools_mcp_server/README.md"), 'The promise to keep it while the Tool Bridge is pre-release left its README.');
    foreach (glob("$root/modules/*/*.info.yml") ?: [] as $file) {
      if (str_ends_with($file, '/mcp_tools_mcp_server.info.yml')) {
        continue;
      }
      $info = Yaml::decode((string) file_get_contents($file));
      $this->assertSame('experimental', $info['lifecycle'] ?? NULL, basename($file) . ' is not experimental.');
    }
  }

}
