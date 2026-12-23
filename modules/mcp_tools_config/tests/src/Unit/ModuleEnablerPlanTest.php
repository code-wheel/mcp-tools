<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_config\Unit;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DrupalKernelInterface;
use Drupal\Core\Extension\Dependency;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools_config\Service\ModuleEnabler;
use Drupal\Tests\UnitTestCase;

/**
 * What ModuleEnabler::plan() refuses, on a made-up codebase.
 *
 * The cases no module of the test sites shows: a refused module pulled in
 * as a dependency, a version a module asks of another, a module that brings
 * tools for AI clients, a hidden module that is not a test. Each is refused
 * before Drupal's checks before an install, which need a site.
 */
#[Group('mcp_tools_config')]
final class ModuleEnablerPlanTest extends UnitTestCase {

  /**
   * A temporary app root, for the folders a module has.
   */
  private string $appRoot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->appRoot = sys_get_temp_dir() . '/mcp_tools_enabler_' . bin2hex(random_bytes(6));
    mkdir($this->appRoot . '/modules', 0755, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->appRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
      $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($this->appRoot);
    parent::tearDown();
  }

  /**
   * A module of the made-up codebase.
   *
   * @param string $name
   *   The machine name.
   * @param array $info
   *   Its info, over the defaults.
   * @param array<string, string> $requires
   *   What it needs: name => dependency string ("drupal:node (>=11)").
   */
  private function module(string $name, array $info = [], array $requires = []): Extension {
    mkdir($this->appRoot . "/modules/$name", 0755, TRUE);
    touch($this->appRoot . "/modules/$name/$name.info.yml");
    $extension = new Extension($this->appRoot, 'module', "modules/$name/$name.info.yml");
    $extension->info = $info + ['name' => $name, 'package' => 'Other', 'version' => '1.0.0'];
    $extension->requires = array_map(static fn (string $dependency): Dependency => Dependency::createFromString($dependency), $requires);
    return $extension;
  }

  /**
   * The enabler over these modules, none of them enabled.
   *
   * @param \Drupal\Core\Extension\Extension[] $modules
   *   By name.
   */
  private function enabler(array $modules, int $resets = 1): ModuleEnabler {
    $list = $this->createMock(ModuleExtensionList::class);
    $list->expects($this->exactly($resets))->method('reset')->willReturnSelf();
    $list->method('getList')->willReturn($modules);
    $handler = $this->createStub(ModuleHandlerInterface::class);
    $handler->method('moduleExists')->willReturn(FALSE);
    $kernel = $this->createStub(DrupalKernelInterface::class);
    $kernel->method('getAppRoot')->willReturn($this->appRoot);
    return new ModuleEnabler(
      $list,
      $handler,
      $this->createStub(ModuleInstallerInterface::class),
      $this->createStub(AccessManager::class),
      $this->createStub(AuditLogger::class),
      $this->createStub(MessengerInterface::class),
      $kernel,
      $this->createStub(AccountInterface::class),
    );
  }

  /**
   * A module that needs a refused one is refused, naming it.
   */
  public function testARefusedModuleAsADependencyIsNamed(): void {
    $modules = [
      'site_tools' => $this->module('site_tools', [], ['mcp_tools_cache' => 'mcp_tools:mcp_tools_cache']),
      'mcp_tools_cache' => $this->module('mcp_tools_cache'),
    ];
    $plan = $this->enabler($modules)->plan('site_tools');
    $this->assertSame([], $plan['enable']);
    $this->assertStringContainsString("needs 'mcp_tools_cache'", (string) $plan['refusal']);
    $this->assertStringContainsString('not enabled through MCP', (string) $plan['refusal']);
  }

  /**
   * The version a module asks of another is held, as the Extend page does.
   */
  public function testTheVersionAModuleAsksIsHeld(): void {
    $modules = [
      'needs_new' => $this->module('needs_new', [], ['old_lib' => 'old_lib:old_lib (>=2.0)']),
      'old_lib' => $this->module('old_lib', ['version' => '1.3.0']),
    ];
    $plan = $this->enabler($modules)->plan('needs_new');
    $this->assertStringContainsString('old_lib', (string) $plan['refusal']);
    $this->assertStringContainsString('>=2.0', (string) $plan['refusal']);
    $this->assertStringContainsString('1.3.0', (string) $plan['refusal']);
  }

  /**
   * A module that brings tools for AI clients is the user's to add.
   */
  public function testAModuleThatBringsToolsIsRefused(): void {
    $modules = ['more_tools' => $this->module('more_tools')];
    mkdir($this->appRoot . '/modules/more_tools/src/Plugin/tool/Tool', 0755, TRUE);
    $plan = $this->enabler($modules)->plan('more_tools');
    $this->assertStringContainsString('brings tools for AI clients', (string) $plan['refusal']);
    $this->assertStringContainsString('--other-modules=more_tools', (string) $plan['refusal']);
  }

  /**
   * A hidden module that is not a test is called hidden.
   */
  public function testAHiddenModuleIsCalledHidden(): void {
    $modules = ['quiet' => $this->module('quiet', ['hidden' => TRUE])];
    $plan = $this->enabler($modules)->plan('quiet');
    $this->assertStringContainsString('hidden', (string) $plan['refusal']);
    $this->assertStringNotContainsString('tests', (string) $plan['refusal']);
  }

  /**
   * An experimental module only when asked for; deprecated ones never.
   *
   * Here and not on a test site: which core modules are experimental or
   * deprecated changes with each Drupal version (Drupal 12 has no
   * deprecated one, and Drupal 11.4's only visible experimental one brings
   * tools).
   */
  public function testTheLifecycleOfAModuleIsHeld(): void {
    $modules = [
      'trying' => $this->module('trying', ['lifecycle' => 'experimental']),
      'going' => $this->module('going', ['lifecycle' => 'deprecated']),
      'gone' => $this->module('gone', ['lifecycle' => 'obsolete']),
      'uses_trying' => $this->module('uses_trying', [], ['trying' => 'trying:trying']),
    ];
    $enabler = $this->enabler($modules, 5);
    $this->assertStringContainsString('allow_experimental', (string) $enabler->plan('trying')['refusal']);
    // One that needs an experimental module needs the word too.
    $this->assertStringContainsString('allow_experimental', (string) $enabler->plan('uses_trying')['refusal']);
    // Asked for: not refused for its lifecycle (Drupal's checks before an
    // install come next, which need a site).
    $this->assertStringContainsString('deprecated', (string) $enabler->plan('going', TRUE)['refusal']);
    $this->assertStringContainsString('obsolete', (string) $enabler->plan('gone', TRUE)['refusal']);
    $this->assertStringContainsString('allow_experimental', (string) $enabler->plan('uses_trying')['refusal']);
  }

  /**
   * The list is read again before every plan, as the Extend page does.
   */
  public function testTheListIsReadAgain(): void {
    $enabler = $this->enabler(['quiet' => $this->module('quiet', ['hidden' => TRUE])], 2);
    $enabler->plan('quiet');
    $enabler->plan('quiet');
  }

}
