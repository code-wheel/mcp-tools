<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_config\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;
use Drupal\user\Entity\User;

/**
 * Enabling a module that is in the codebase, behind a person's yes.
 *
 * A site builder adds modules (Drupal CMS through Project Browser and its
 * recipes); through MCP nothing could. Composer and Project Browser stay
 * the person's: only a module already in the codebase is enabled.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_config')]
final class EnableModuleKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * The scopes of the session the calls come from.
   *
   * @var string[]
   */
  private array $scopes = ['read', 'write', 'admin'];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'update', 'tool', 'mcp_tools', 'mcp_tools_config'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'user', 'mcp_tools']);
    $this->actAsSiteAdmin();
  }

  /**
   * A call, with the services of the container as it is now.
   *
   * An install rebuilds the container, and the new access manager has no
   * scopes set: each call sets the session's, as each HTTP request does
   * (the STDIO server keeps them for the process).
   */
  private function enable(string $module, bool $allowExperimental = FALSE): array {
    \Drupal::service('mcp_tools.access_manager')->setScopes($this->scopes);
    return \Drupal::service('mcp_tools_config.module_enabler')->enable($module, $allowExperimental);
  }

  /**
   * Whether a module is enabled now.
   */
  private function enabled(string $module): bool {
    return \Drupal::moduleHandler()->moduleExists($module);
  }

  /**
   * A module and the modules it needs are enabled, and the answer says so.
   */
  public function testAModuleIsEnabledWithWhatItNeeds(): void {
    $result = $this->enable('datetime_range');
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertTrue($this->enabled('datetime_range'));
    $this->assertTrue($this->enabled('datetime'));
    $this->assertEqualsCanonicalizing(['datetime_range', 'datetime'], $result['data']['enabled']);
    $this->assertStringContainsString('datetime', $result['data']['message']);

    // Enabled already: nothing to do, and said so.
    $again = $this->enable('datetime_range');
    $this->assertTrue($again['success'] ?? FALSE, json_encode($again));
    $this->assertSame([], $again['data']['enabled']);
    $this->assertStringContainsString('already enabled', $again['data']['message']);
  }

  /**
   * The new permissions that no role has yet are named.
   */
  public function testTheNewPermissionsNobodyHasAreNamed(): void {
    $result = $this->enable('contextual');
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertContains('access contextual links', $result['data']['new_permissions']);
  }

  /**
   * Adding code is the person's: a module not in the codebase is refused.
   */
  public function testAModuleNotInTheCodebaseIsRefused(): void {
    $result = $this->enable('no_such_module_here');
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('composer require', $result['error']);

    // A name close to one that is there is named.
    $typo = $this->enable('datetime_rnge');
    $this->assertFalse($typo['success']);
    $this->assertStringContainsString('datetime_range', $typo['error']);
    $this->assertFalse($this->enabled('datetime_range'));
  }

  /**
   * Some modules are never enabled through MCP, whether there or not.
   */
  public function testModulesThatAreNeverEnabledThroughMcp(): void {
    // MCP Tools' own: more tools and other rules for the agent itself.
    $own = $this->enable('mcp_tools_cache');
    $this->assertFalse($own['success']);
    $this->assertStringContainsString('mcp-tools:setup', $own['error']);
    $this->assertFalse($this->enabled('mcp_tools_cache'));

    // A module that runs PHP or shows the site's secrets.
    $devel = $this->enable('devel');
    $this->assertFalse($devel['success']);
    $this->assertStringContainsString('PHP', $devel['error']);

    // A module of tests.
    $test = $this->enable('foreign_tool_test');
    $this->assertFalse($test['success']);
    $this->assertStringContainsString('test', $test['error']);
    $this->assertFalse($this->enabled('foreign_tool_test'));
  }

  /**
   * The admin scope and Drupal's own permission for it.
   */
  public function testTheAdminScopeAndAdministerModules(): void {
    $this->scopes = ['read', 'write'];
    $noAdmin = $this->enable('datetime_range');
    $this->assertFalse($noAdmin['success']);
    $this->assertFalse($this->enabled('datetime_range'));

    $this->scopes = ['read', 'write', 'admin'];
    $builder = User::create(['name' => 'builder', 'status' => 1]);
    $builder->save();
    $this->container->get('current_user')->setAccount($builder);
    $denied = $this->enable('datetime_range');
    $this->assertFalse($denied['success']);
    $this->assertStringContainsString('administer modules', $denied['error']);
    $this->assertFalse($this->enabled('datetime_range'));

    // Also on a site where MCP Tools does not follow Drupal's access for
    // other tools (from before 1.0.0-beta43, or switched off).
    $this->config('mcp_tools.settings')->set('access.entity_access', FALSE)->save();
    $stillDenied = $this->enable('datetime_range');
    $this->assertFalse($stillDenied['success']);
    $this->assertStringContainsString('administer modules', $stillDenied['error']);
    $this->assertFalse($this->enabled('datetime_range'));
  }

  /**
   * Config-only mode refuses it: an install can make content.
   */
  public function testConfigOnlyModeRefusesIt(): void {
    $this->config('mcp_tools.settings')->set('access.config_only_mode', TRUE)->save();
    $result = $this->enable('datetime_range');
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('config-only mode', $result['error']);
    $this->assertFalse($this->enabled('datetime_range'));
  }

  /**
   * The person is asked first, with what would be enabled.
   */
  public function testThePersonIsAskedFirst(): void {
    \Drupal::service('mcp_tools.access_manager')->setScopes($this->scopes);
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_config_enable_module');
    $reason = $tool->reasonToAsk(['module' => 'datetime_range']);
    $this->assertIsString($reason);
    $this->assertStringContainsString('datetime_range', $reason);
    $this->assertStringContainsString('datetime', $reason);
    // Nothing to ask for a call that is refused, or has nothing to do.
    $this->assertNull($tool->reasonToAsk(['module' => 'no_such_module_here']));
    $this->assertNull($tool->reasonToAsk(['module' => 'user']));
  }

}
