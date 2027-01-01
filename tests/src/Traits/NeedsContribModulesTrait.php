<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Traits;

/**
 * For kernel tests of contributed modules that not every test site has.
 *
 * The full test site has them all, and verify's tests.skipped fails when a
 * test is skipped on every site.
 */
trait NeedsContribModulesTrait {

  /**
   * Enables modules, or skips the test where the codebase lacks one.
   *
   * @param string[] $contrib
   *   The contributed modules the test needs.
   * @param string[] $submodules
   *   The submodules of MCP Tools to enable with them.
   */
  protected function enableContribModules(array $contrib, array $submodules): void {
    foreach ($contrib as $module) {
      if (!$this->container->get('extension.list.module')->exists($module)) {
        $this->markTestSkipped("Needs $module in the codebase (the full test site has it).");
      }
    }
    $this->enableModules([...$contrib, ...$submodules]);
  }

}
