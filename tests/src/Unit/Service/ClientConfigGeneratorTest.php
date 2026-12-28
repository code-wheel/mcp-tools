<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\mcp_tools\Service\ClientConfigGenerator;
use Drupal\Tests\UnitTestCase;

/**
 * Tests for ClientConfigGenerator service.
 */
#[CoversClass(ClientConfigGenerator::class)]
#[Group('mcp_tools')]
class ClientConfigGeneratorTest extends UnitTestCase {

  protected ClientConfigGenerator $generator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->generator = new ClientConfigGenerator();
  }

  /**
   * Tests DDEV environment config generation.
   */
  public function testDdevConfig(): void {
    $config = $this->generator->buildConfig('/var/www/html/web', TRUE, FALSE);

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('ddev', $server['command']);
    $this->assertSame('/var/www/html', $server['cwd']);
    $this->assertSame([
      'drush',
      'mcp-tools:serve',
      '--quiet',
      '--uid=1',
      '--scope=read,write',
    ], $server['args']);
  }

  /**
   * Tests Lando environment config generation.
   */
  public function testLandoConfig(): void {
    $config = $this->generator->buildConfig('/app/web', FALSE, TRUE);

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('lando', $server['command']);
    $this->assertSame('/app', $server['cwd']);
    $this->assertSame([
      'drush',
      'mcp-tools:serve',
      '--quiet',
      '--uid=1',
      '--scope=read,write',
    ], $server['args']);
  }

  /**
   * Tests bare-metal environment config generation.
   */
  public function testBareMetalConfig(): void {
    $config = $this->generator->buildConfig('/var/www/drupal', FALSE, FALSE);

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('/var/www/drupal/vendor/bin/drush', $server['command']);
    $this->assertSame('/var/www/drupal', $server['cwd']);
    $this->assertSame([
      'mcp-tools:serve',
      '--quiet',
      '--uid=1',
      '--scope=read,write',
    ], $server['args']);
  }

  /**
   * Drush is named where Composer put it, not under the web root.
   *
   * A site built from drupal/recommended-project keeps vendor/ beside web/.
   * The config named web/vendor/bin/drush, which does not exist there.
   */
  public function testBareMetalConfigNamesDrushInTheRealVendorFolder(): void {
    $config = $this->generator->buildConfig('/var/www/project/web', FALSE, FALSE, 'read,write', '1', '/var/www/project/vendor');

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('/var/www/project/vendor/bin/drush', $server['command']);
    $this->assertSame('/var/www/project/web', $server['cwd']);
  }

  /**
   * The project folder is the one that holds vendor/, whatever the layout.
   */
  public function testProjectRootWhenTheWebRootIsTheProject(): void {
    $config = $this->generator->buildConfig('/var/www/html', TRUE, FALSE, 'read,write', '1', '/var/www/html/vendor');

    $this->assertSame('/var/www/html', $config['mcpServers']['drupal']['cwd']);
  }

  /**
   * Tests custom scope option.
   */
  public function testCustomScope(): void {
    $config = $this->generator->buildConfig('/var/www/drupal', FALSE, FALSE, 'read');

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('--scope=read', $server['args'][3]);
  }

  /**
   * Tests custom uid option.
   */
  public function testCustomUid(): void {
    $config = $this->generator->buildConfig('/var/www/drupal', FALSE, FALSE, 'read,write', '42');

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('--uid=42', $server['args'][2]);
  }

  /**
   * Tests DDEV takes precedence when both DDEV and Lando are set.
   */
  public function testDdevTakesPrecedenceOverLando(): void {
    $config = $this->generator->buildConfig('/var/www/html/web', TRUE, TRUE);

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('ddev', $server['command']);
  }

  /**
   * Tests DDEV config with custom scope and uid.
   */
  public function testDdevCustomOptions(): void {
    $config = $this->generator->buildConfig('/var/www/html/web', TRUE, FALSE, 'read', '5');

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('ddev', $server['command']);
    $this->assertSame('--uid=5', $server['args'][3]);
    $this->assertSame('--scope=read', $server['args'][4]);
  }

  /**
   * Tests Lando config with custom scope and uid.
   */
  public function testLandoCustomOptions(): void {
    $config = $this->generator->buildConfig('/app/web', FALSE, TRUE, 'admin', '99');

    $server = $config['mcpServers']['drupal'];
    $this->assertSame('lando', $server['command']);
    $this->assertSame('--uid=99', $server['args'][3]);
    $this->assertSame('--scope=admin', $server['args'][4]);
  }

  /**
   * Tests the output always has the mcpServers.drupal structure.
   */
  public function testOutputStructure(): void {
    foreach ([
      ['/var/www/html/web', TRUE, FALSE],
      ['/app/web', FALSE, TRUE],
      ['/var/www/drupal', FALSE, FALSE],
    ] as [$root, $ddev, $lando]) {
      $config = $this->generator->buildConfig($root, $ddev, $lando);

      $this->assertArrayHasKey('mcpServers', $config);
      $this->assertArrayHasKey('drupal', $config['mcpServers']);
      $this->assertArrayHasKey('command', $config['mcpServers']['drupal']);
      $this->assertArrayHasKey('args', $config['mcpServers']['drupal']);
      $this->assertArrayHasKey('cwd', $config['mcpServers']['drupal']);
    }
  }

  /**
   * Tests that bare-metal args do NOT include 'drush' prefix.
   *
   * DDEV/Lando wrap drush via their CLI, so args include 'drush'.
   * Bare metal invokes drush directly, so args should not.
   */
  public function testBareMetalArgsOmitDrushPrefix(): void {
    $config = $this->generator->buildConfig('/var/www/drupal', FALSE, FALSE);

    $args = $config['mcpServers']['drupal']['args'];
    $this->assertSame('mcp-tools:serve', $args[0]);
  }

  /**
   * Tests that DDEV/Lando args include 'drush' prefix.
   */
  public function testContainerArgsIncludeDrushPrefix(): void {
    $ddev = $this->generator->buildConfig('/var/www/html/web', TRUE, FALSE);
    $this->assertSame('drush', $ddev['mcpServers']['drupal']['args'][0]);

    $lando = $this->generator->buildConfig('/app/web', FALSE, TRUE);
    $this->assertSame('drush', $lando['mcpServers']['drupal']['args'][0]);
  }

  /**
   * Tests JSON serializability of the output.
   */
  public function testJsonSerializable(): void {
    $config = $this->generator->buildConfig('/var/www/drupal', FALSE, FALSE);

    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $this->assertNotFalse($json);
    $this->assertJson($json);

    $decoded = json_decode($json, TRUE);
    $this->assertSame($config, $decoded);
  }

  /**
   * From Drush 15, drush itself runs nothing: core's dr does.
   */
  public function testConsoleForADrushVersion(): void {
    $this->assertSame('drush', ClientConfigGenerator::consoleFor('13.8.1.0', TRUE));
    $this->assertSame('drush', ClientConfigGenerator::consoleFor('14.9999999.9999999.9999999-dev', TRUE));
    $this->assertSame('dr', ClientConfigGenerator::consoleFor('15.0.1.0', TRUE));
    $this->assertSame('dr', ClientConfigGenerator::consoleFor(NULL, TRUE), 'A site without Drush has core\'s dr.');
    $this->assertSame('drush', ClientConfigGenerator::consoleFor(NULL, FALSE));
  }

  /**
   * With dr, each environment starts dr and not drush.
   */
  public function testConfigStartsDr(): void {
    $of = fn(bool $ddev, bool $lando): array => $this->generator->buildConfig('/p/web', $ddev, $lando, 'read', '1', '/p/vendor', 'dr')['mcpServers']['drupal'];
    $rest = ['mcp-tools:serve', '--quiet', '--uid=1', '--scope=read'];

    $this->assertSame('/p/vendor/bin/dr', $of(FALSE, FALSE)['command']);
    $this->assertSame($rest, $of(FALSE, FALSE)['args']);
    $this->assertSame(['exec', 'dr', ...$rest], $of(TRUE, FALSE)['args']);
    $this->assertSame(['php', 'vendor/bin/dr', ...$rest], $of(FALSE, TRUE)['args']);
  }

  /**
   * An entry setup wrote is moved to dr with its options; others are not.
   */
  public function testMoveToDr(): void {
    $own = (object) ['command' => '/p/vendor/bin/drush', 'args' => ['mcp-tools:serve', '--uid=7'], 'env' => (object) ['A' => 'b']];
    $this->assertTrue(ClientConfigGenerator::moveToDr($own, '/p/vendor'));
    $this->assertEquals((object) ['command' => '/p/vendor/bin/dr', 'args' => ['mcp-tools:serve', '--uid=7'], 'env' => (object) ['A' => 'b']], $own);

    $ddev = (object) ['command' => 'ddev', 'args' => ['drush', 'mcp-tools:serve']];
    $this->assertTrue(ClientConfigGenerator::moveToDr($ddev, '/p/vendor'));
    $this->assertSame(['exec', 'dr', 'mcp-tools:serve'], $ddev->args);

    $site = (object) ['command' => '/p/vendor/bin/drush', 'args' => ['--uri=https://two', 'mcp-tools:serve', '--gateway']];
    $this->assertTrue(ClientConfigGenerator::moveToDr($site, '/p/vendor'));
    $this->assertSame(['--url=https://two', 'mcp-tools:serve', '--gateway'], $site->args);

    $env = (object) ['command' => '/p/vendor/bin/drush', 'args' => ['mcp-tools:serve'], 'env' => (object) ['DRUSH_OPTIONS_URI' => 'https://two']];
    $this->assertNull(ClientConfigGenerator::moveToDr($env, '/p/vendor'), 'Dr would serve the default site.');

    foreach ([
      ['drush', ['mcp-tools:serve']],
      ['/p/vendor/bin/drush', ['--root=/p', 'mcp-tools:serve']],
      ['ssh', ['host', '/srv/vendor/bin/drush', 'mcp-tools:serve']],
      ['bash', ['-c', 'cd /p && vendor/bin/drush mcp-tools:serve']],
      ['C:\\p\\vendor\\bin\\drush.bat', ['mcp-tools:serve']],
      ['/p/vendor/bin/drush', ['-l', 'site2', 'mcp-tools:serve']],
      ['ddev', ['drush', '-y', 'mcp-tools:serve']],
    ] as [$command, $args]) {
      $entry = (object) ['command' => $command, 'args' => $args];
      $this->assertNull(ClientConfigGenerator::moveToDr($entry, '/p/vendor'));
      $this->assertEquals((object) ['command' => $command, 'args' => $args], $entry, 'A hand-written entry is left alone.');
    }

    $done = (object) ['command' => '/p/vendor/bin/dr', 'args' => ['mcp-tools:serve']];
    $this->assertFalse(ClientConfigGenerator::moveToDr($done, '/p/vendor'));
  }

}
