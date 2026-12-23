<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_policy\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\GatewayToolInterface;
use Drupal\Tests\mcp_tools\Traits\ConsoleCommandTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The mcp-tools:bridge command: MCP Tools' tools on MCP Server, in one step.
 *
 * Strategy E1 (2026-12-08, his yes): a site on MCP Server (Agent Access's
 * stack) maps each tool through a form of Tool Bridge. The command maps
 * the site's MCP Tools tools at once; mcp_tools_policy holds them to MCP
 * Tools' rules there.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class BridgeCommandKernelTest extends KernelTestBase {

  use ConsoleCommandTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'dblog',
    'update',
    'serialization',
    'tool',
    'mcp_tools',
    'mcp_tools_cache',
    'mcp_server',
    'mcp_server_tool_bridge',
    'foreign_tool_test',
    'mcp_tools_policy',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists('Drupal\mcp_server\McpServerFactory') || !class_exists('Drupal\mcp_server_tool_bridge\Entity\McpToolConfig')) {
      $this->markTestSkipped('Needs MCP Server and MCP Server Tool Bridge on the site.');
    }
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['mcp_tools']);
  }

  /**
   * Runs the command; returns its exit code and what it printed.
   *
   * @return array{0: int, 1: string}
   *   The exit code and the output.
   */
  private function bridge(array $options = []): array {
    $input = [];
    foreach ($options + ['read-only' => FALSE, 'remove' => FALSE, 'gateway' => FALSE] as $name => $on) {
      if ($on) {
        $input["--$name"] = TRUE;
      }
    }
    // One output for stdout and stderr, as the command's output was.
    $tester = new CommandTester($this->command('mcp-tools:bridge'));
    $code = $tester->execute($input);
    return [$code, $tester->getDisplay()];
  }

  /**
   * The command is dr's, by name and alias, and Drush's, the same.
   */
  public function testTheCommandIsCoresAndDrushs(): void {
    $this->assertCoresAndDrushs('Drupal\mcp_tools_policy', [
      'mcp-tools:bridge' => ['BridgeCommand', ['mcp-bridge']],
    ]);
    $definition = $this->command('mcp-bridge')->getDefinition();
    $this->assertSame(['read-only', 'remove', 'gateway'], array_keys($definition->getOptions()));
    foreach ($definition->getOptions() as $name => $option) {
      $this->assertFalse($option->acceptValue(), $name);
    }
  }

  /**
   * The ids of the bridge's tool configs, by the Tool API tool each maps.
   *
   * @return array<string, string>
   *   Config id by tool id.
   */
  private function mapped(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('mcp_tool_config');
    $storage->resetCache();
    $mapped = [];
    foreach ($storage->loadMultiple() as $config) {
      $mapped[(string) $config->get('tool_id')] = (string) $config->id();
    }
    ksort($mapped);
    return $mapped;
  }

  /**
   * The MCP Tools tools on this site, by operation.
   *
   * @return string[]
   *   Tool ids.
   */
  private function ours(?string $operation = NULL): array {
    $ids = [];
    foreach ($this->container->get('plugin.manager.tool')->getDefinitions() as $id => $definition) {
      // The gateway's three are mapped only when asked for (--gateway).
      $gateway = is_a((string) $definition->getClass(), GatewayToolInterface::class, TRUE);
      if (!$gateway && str_starts_with((string) $definition->getProvider(), 'mcp_tools') && ($operation === NULL || $definition->getOperation()?->value === $operation)) {
        $ids[] = (string) $id;
      }
    }
    sort($ids);
    return $ids;
  }

  /**
   * Every MCP Tools tool is mapped once, and MCP Server lists it.
   */
  public function testEveryToolIsMappedOnceAndListed(): void {
    [$code, $said] = $this->bridge();
    $this->assertSame(0, $code, $said);
    $mapped = $this->mapped();
    $this->assertSame($this->ours(), array_keys($mapped), 'Not every MCP Tools tool was mapped, or another module\'s was.');
    $this->assertSame('mcp_cache_rebuild', $mapped['mcp_cache_rebuild'] ?? NULL);
    $this->assertArrayNotHasKey('foreign_test_write', $mapped, 'Another module\'s tool was mapped.');
    $this->assertStringContainsString('tool_api__', $said);

    drupal_flush_all_caches();
    $listed = array_map('strval', array_keys($this->container->get('plugin.manager.mcp_server.tool')->getDefinitions()));
    $this->assertNotEmpty(array_filter($listed, static fn(string $id): bool => str_ends_with($id, 'mcp_cache_rebuild')), 'MCP Server does not list a mapped tool.');

    [$code, $said] = $this->bridge();
    $this->assertSame(0, $code, $said);
    $this->assertSame($mapped, $this->mapped(), 'A second run mapped again.');
    $this->assertStringContainsString('mapped already', $said);
  }

  /**
   * --read-only maps only the tools that read.
   */
  public function testReadOnlyMapsOnlyReads(): void {
    [$code, $said] = $this->bridge(['read-only' => TRUE]);
    $this->assertSame(0, $code, $said);
    $this->assertSame($this->ours('read'), array_keys($this->mapped()));
    $this->assertNotSame($this->ours(), $this->ours('read'), 'This site has no tool that writes, so the test proves nothing.');
  }

  /**
   * --remove takes away MCP Tools' mappings, and only those.
   */
  public function testRemoveTakesAwayOnlyOurs(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('mcp_tool_config');
    $storage->create([
      'id' => 'theirs',
      'tool_id' => 'foreign_test_write',
      'status' => TRUE,
    ])->save();
    $this->bridge();
    // One of ours that a person mapped by hand, under a name of their own.
    $storage->load('mcp_cache_rebuild')->delete();
    $storage->create(['id' => 'cache_by_hand', 'tool_id' => 'mcp_cache_rebuild', 'status' => TRUE])->save();
    [$code, $said] = $this->bridge(['remove' => TRUE]);
    $this->assertSame(0, $code, $said);
    $this->assertSame(['foreign_test_write' => 'theirs', 'mcp_cache_rebuild' => 'cache_by_hand'], $this->mapped(), 'It took away more than its own mappings.');
  }

  /**
   * The gateway's three, and nothing else, with --gateway.
   *
   * A client pays some 300 tokens a tool on every connection: with the
   * three it reaches every tool for about 660.
   */
  public function testTheGatewayIsMappedOnlyWhenAskedFor(): void {
    [$code, $said] = $this->bridge(['gateway' => TRUE]);
    $this->assertSame(0, $code, $said);
    $this->assertSame(['mcp_gateway_describe', 'mcp_gateway_find', 'mcp_gateway_run'], array_keys($this->mapped()));
    $this->assertStringContainsString('tool_api__mcp_gateway_run', $said);

    // Without it, every tool but the gateway's.
    $this->container->get('entity_type.manager')->getStorage('mcp_tool_config')->delete($this->container->get('entity_type.manager')->getStorage('mcp_tool_config')->loadMultiple());
    $this->bridge();
    $this->assertArrayNotHasKey('mcp_gateway_run', $this->mapped());

    // The gateway beside tools mapped one by one: said, as each still
    // costs a client its tokens.
    [$code, $said] = $this->bridge(['gateway' => TRUE]);
    $this->assertSame(0, $code, $said);
    $this->assertStringContainsString('one by one', $said);

    // --remove with --gateway takes away the three only.
    [$code, $said] = $this->bridge(['gateway' => TRUE, 'remove' => TRUE]);
    $this->assertSame(0, $code, $said);
    $this->assertSame($this->ours(), array_keys($this->mapped()));

    // --read-only would leave out run: refused, nothing mapped.
    [$code, $said] = $this->bridge(['gateway' => TRUE, 'read-only' => TRUE]);
    $this->assertSame(1, $code, $said);
    $this->assertArrayNotHasKey('mcp_gateway_find', $this->mapped());
  }

}
