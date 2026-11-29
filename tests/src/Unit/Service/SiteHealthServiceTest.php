<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\State\StateInterface;
use Drupal\mcp_tools\Service\SiteHealthService;
use Drupal\Tests\UnitTestCase;

#[\PHPUnit\Framework\Attributes\CoversClass(\Drupal\mcp_tools\Service\SiteHealthService::class)]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools')]
final class SiteHealthServiceTest extends UnitTestCase {

  public function testGetCronStatusReturnsUnknownWhenNeverRun(): void {
    $modules = $this->createStub(ModuleExtensionList::class);
    $modules->method('getAllInstalledInfo')->willReturn([]);

    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnMap([
      ['system.cron_last', 0, 0],
    ]);

    $database = $this->createStub(Connection::class);

    $cronConfig = $this->createMock(ImmutableConfig::class);
    $cronConfig->method('get')->with('threshold.autorun')->willReturn(10800);

    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('system.cron')->willReturn($cronConfig);

    $service = new SiteHealthService(
      $modules,
      $state,
      $database,
      $configFactory,
    );

    $status = $service->getCronStatus();
    $this->assertSame('Never', $status['last_run']);
    $this->assertSame('unknown', $status['status']);
    $this->assertNull($status['seconds_since_last_run']);
  }

  public function testGetInstalledModulesFiltersCoreByDefault(): void {
    $modules = $this->createStub(ModuleExtensionList::class);
    $modules->method('getAllInstalledInfo')->willReturn([
      'system' => ['status' => TRUE, 'package' => 'Core', 'name' => 'System'],
      'mcp_tools' => ['status' => TRUE, 'package' => 'Custom', 'name' => 'MCP Tools'],
      'views' => ['status' => TRUE, 'package' => 'Core', 'name' => 'Views'],
      'contrib_example' => ['status' => TRUE, 'package' => 'Contrib', 'name' => 'Contrib Example'],
    ]);

    $service = new SiteHealthService(
      $modules,
      $this->createStub(StateInterface::class),
      $this->createStub(Connection::class),
      $this->createStub(ConfigFactoryInterface::class),
    );

    $withoutCore = $service->getInstalledModules(FALSE);
    $names = array_column($withoutCore, 'name');
    $this->assertContains('mcp_tools', $names);
    $this->assertContains('contrib_example', $names);
    $this->assertNotContains('system', $names);
    $this->assertNotContains('views', $names);

    $withCore = $service->getInstalledModules(TRUE);
    $namesWithCore = array_column($withCore, 'name');
    $this->assertContains('system', $namesWithCore);
    $this->assertContains('views', $namesWithCore);
  }

  public function testGetSiteStatusIncludesModuleSummary(): void {
    $modules = $this->createStub(ModuleExtensionList::class);
    // The shape core really returns: the info of installed modules only,
    // with no "status" key. The old fixture invented that key plus a
    // disabled module, which hid that the service counted 0 on real sites
    // (see ToolSmokeKernelTest::testSiteStatusCountsInstalledModules).
    $modules->method('getAllInstalledInfo')->willReturn([
      'system' => ['package' => 'Core'],
      'workspaces' => ['package' => 'Core (Experimental)'],
      'mcp_tools' => ['package' => 'Custom'],
      'contrib_example' => ['package' => 'Contrib'],
    ]);

    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnMap([
      ['system.cron_last', 0, 0],
      ['system.maintenance_mode', FALSE, FALSE],
    ]);

    $database = $this->createStub(Connection::class);
    $database->method('driver')->willReturn('sqlite');
    $database->method('version')->willReturn('3');

    $siteConfig = $this->createStub(ImmutableConfig::class);
    $siteConfig->method('get')->willReturnMap([
      ['name', 'Test site'],
      ['uuid', 'test-uuid'],
    ]);

    $extensionConfig = $this->createMock(ImmutableConfig::class);
    $extensionConfig->method('get')->with('profile')->willReturn('minimal');

    $cronConfig = $this->createMock(ImmutableConfig::class);
    $cronConfig->method('get')->with('threshold.autorun')->willReturn(10800);

    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturnMap([
      ['system.site', $siteConfig],
      ['core.extension', $extensionConfig],
      ['system.cron', $cronConfig],
    ]);

    $service = new SiteHealthService(
      $modules,
      $state,
      $database,
      $configFactory,
    );

    $status = $service->getSiteStatus();
    $this->assertSame('Test site', $status['site_name']);
    $this->assertSame('test-uuid', $status['site_uuid']);

    $moduleSummary = $status['modules'];
    $this->assertSame(4, $moduleSummary['total_installed']);
    $this->assertSame(2, $moduleSummary['core_count'], 'Core and "Core (Experimental)" both count as core.');
    $this->assertSame(1, $moduleSummary['custom_count']);
    $this->assertSame(1, $moduleSummary['contrib_count']);
  }

}

