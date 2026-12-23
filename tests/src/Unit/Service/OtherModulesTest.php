<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\Tests\UnitTestCase;

/**
 * A module is MCP Tools' own by its name and its folder, not its name alone.
 *
 * A module of another project named mcp_tools_something was offered as one
 * of ours, so the site's choice of other modules could not reach it (review
 * of beta34, 2026-11-28).
 */
#[Group('mcp_tools')]
final class OtherModulesTest extends UnitTestCase {

  /**
   * Ours inside the folder; a lookalike name outside it is another module.
   */
  public function testOwnIsTheNameAndTheFolder(): void {
    $paths = [
      'mcp_tools' => 'modules/contrib/mcp_tools',
      'mcp_tools_content' => 'modules/contrib/mcp_tools/modules/mcp_tools_content',
      'mcp_tools_extra' => 'modules/contrib/mcp_tools_extra',
      'mcp_tools_write_detector_test' => 'modules/contrib/mcp_tools/tests/modules/mcp_tools_write_detector_test',
    ];
    $modules = $this->createStub(ModuleExtensionList::class);
    $modules->method('exists')->willReturnCallback(static fn(string $name): bool => isset($paths[$name]));
    $modules->method('getPath')->willReturnCallback(static fn(string $name): string => $paths[$name]);
    $container = new ContainerBuilder();
    $container->set('extension.list.module', $modules);
    \Drupal::setContainer($container);

    $this->assertTrue(OtherModules::isOwn('mcp_tools'));
    $this->assertTrue(OtherModules::isOwn('mcp_tools_content'));
    $this->assertTrue(OtherModules::isOwn('mcp_tools_write_detector_test'));
    $this->assertFalse(OtherModules::isOwn('mcp_tools_extra'), 'A module outside MCP Tools is taken for ours by its name.');
    $this->assertFalse(OtherModules::isOwn('tool_belt_content'));
  }

}
