<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A tool that says it cannot work here is not offered.
 *
 * Tool API lets a tool say that what it needs is missing (an API key, a
 * setting): checkRequirements(), meant for listings to leave the tool out
 * (#3582975). Our server never asked: another module's tool with no key
 * was listed, and a model spent calls on it (found 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ForeignRequirementsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'foreign_tool_test'];

  /**
   * The tools the one rule of every listing lets through.
   *
   * @return string[]
   *   The plugin IDs listed.
   */
  private function listed(): array {
    $access = $this->container->get('mcp_tools.access_manager');
    $definitions = $this->container->get('plugin.manager.tool')->getDefinitions();
    return array_keys(array_filter($definitions, static fn($definition): bool => $access->listsTool($definition)));
  }

  /**
   * Not listed while its requirement is unmet; listed once it is met.
   */
  public function testAToolWithAnUnmetRequirementIsNotListed(): void {
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write', 'admin'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);

    $listed = $this->listed();
    $this->assertContains('foreign_test_read', $listed);
    $this->assertNotContains('foreign_test_needs_key', $listed, 'A tool that says it cannot work here was offered.');

    // The whole list, when the site asks for it, leaves it out too.
    $this->config('mcp_tools.settings')->set('access.list_all_tools', TRUE)->save();
    $this->assertNotContains('foreign_test_needs_key', $this->listed());
    $this->config('mcp_tools.settings')->set('access.list_all_tools', FALSE)->save();

    // The door agrees with the list, and says why in the tool's words.
    $policy = $this->container->get('mcp_tools.tool_policy');
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_needs_key');
    $refusal = $policy->admit($definition);
    $this->assertInstanceOf(ToolRefusal::class, $refusal, 'A call by name was let through.');
    $this->assertStringContainsString('The key of the foreign service is not set.', $refusal->message);
    $this->assertNull($policy->admit($this->container->get('plugin.manager.tool')->getDefinition('foreign_test_read')));

    $this->container->get('state')->set('foreign_tool_test.key', 'k');
    $this->container->get('mcp_tools.access_manager')->forgetRequirements();
    $this->assertContains('foreign_test_needs_key', $this->listed(), 'The tool is still left out with its requirement met.');
    $this->assertNull($policy->admit($definition), 'The door still refuses with the requirement met.');
  }

  /**
   * A caller without the tool's permission is not told what it lacks.
   *
   * What a tool says it lacks is its set-up: a key, a service, a setting.
   * The door said it before Tool API asked for the tool's declared
   * permission, so any caller with the read scope learned it (local
   * security review, 2026-11-28).
   */
  public function testTheRequirementIsNotToldToAnyone(): void {
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    // uid 1 first; this user may not use the tool.
    $this->createUser();
    $this->setUpCurrentUser([], ['access content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_needs_key');
    $refusal = $this->container->get('mcp_tools.tool_policy')->admit($definition);
    $this->assertInstanceOf(ToolRefusal::class, $refusal);
    $this->assertStringNotContainsString('foreign service', $refusal->message, 'A caller without the permission was told what the tool lacks.');
    $this->assertSame(ToolRefusal::ACCESS, $refusal->reason);
  }

}
