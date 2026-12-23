<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_ai\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Tool API's own AI connector and ours, enabled on one site.
 *
 * Both make a Drupal AI function call out of each Tool API tool. They had
 * never run together: each tool is there twice, under names that do not
 * clash (tool__ and mcp_tools__), and both build.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_ai')]
final class WithToolAiConnectorKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'update', 'serialization', 'ai', 'tool', 'tool_ai_connector', 'mcp_tools', 'mcp_tools_ai'];

  /**
   * Both sets are there, with names of their own, and each one builds.
   */
  public function testBothOfferTheTool(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['mcp_tools', 'mcp_tools_ai']);
    $manager = $this->container->get('plugin.manager.ai.function_calls');
    $definitions = $manager->getDefinitions();
    $theirs = 'tool:mcp_tools_get_site_status';
    $ours = 'mcp_tools_tool:mcp_tools_get_site_status';
    $this->assertArrayHasKey($theirs, $definitions);
    $this->assertArrayHasKey($ours, $definitions);
    $this->assertNotSame($definitions[$theirs]['function_name'], $definitions[$ours]['function_name']);
    $names = array_column($definitions, 'function_name');
    $this->assertSame(count($names), count(array_unique($names)), 'Two function calls share a name.');
    $this->assertNotNull($manager->createInstance($theirs));
    $this->assertNotNull($manager->createInstance($ours));
  }

  /**
   * A call through Tool API's connector keeps to this site's rules.
   *
   * It ran every tool through Tool API's runner, past the operations opened
   * to Drupal AI, read-only mode, the write limits and the audit line. Its
   * calls run through ours now, under the names agents know.
   */
  public function testTheirCallsKeepOurRules(): void {
    $this->enableModules(['foreign_tool_test']);
    $this->installEntitySchema('user');
    $this->installConfig(['mcp_tools', 'mcp_tools_ai']);
    $this->setUpCurrentUser([], [], TRUE);
    $manager = $this->container->get('plugin.manager.ai.function_calls');

    // The site opens read and explain tools to Drupal AI, as it comes.
    $definitions = $manager->getDefinitions();
    $this->assertArrayHasKey('tool:mcp_tools_get_site_status', $definitions);
    $this->assertSame('tool__mcp_tools_get_site_status', $definitions['tool:mcp_tools_get_site_status']['function_name'], 'The name agents know changed.');
    $this->assertArrayNotHasKey('tool:foreign_test_write', $definitions, 'A write tool the site does not open to Drupal AI is offered through Tool API\'s connector.');

    // Write opened, read-only mode on: their call is refused as ours is.
    $this->config('mcp_tools_ai.settings')->set('exposed_operations', ['read', 'explain', 'write'])->save();
    $this->config('mcp_tools.settings')->set('access.read_only_mode', TRUE)->save();
    $manager->clearCachedDefinitions();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $call = $manager->createInstance('tool:foreign_test_write');
    $call->execute();
    $answer = json_decode($call->getReadableOutput(), TRUE);
    $this->assertFalse($answer['success'] ?? TRUE, 'A write ran through Tool API\'s connector in read-only mode: ' . $call->getReadableOutput());
  }

}
