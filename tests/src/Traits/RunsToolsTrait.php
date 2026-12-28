<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Traits;

use Drupal\tool\Tool\ToolInvocation;

/**
 * Runs a tool in a kernel test the way every caller runs one.
 *
 * Through Tool API's runner: the permission, the inputs and their checks, the
 * tool's own access rule, then the tool. Setting inputs on a tool and calling
 * execute() on it skipped the access rule, and those methods leave Tool API's
 * public interface before its 1.0.0 (#3583092).
 */
trait RunsToolsTrait {

  /**
   * The plugin ID of the tool each call ran.
   *
   * @var \WeakMap<\Drupal\tool\Tool\ToolInvocation, string>|null
   */
  private ?\WeakMap $toolIds = NULL;

  /**
   * Runs one tool call as the current user.
   *
   * @param string $id
   *   The tool's plugin ID.
   * @param array $values
   *   The input values, keyed by input name.
   */
  protected function runTool(string $id, array $values = []): ToolInvocation {
    $call = $this->container->get('tool.runner')->run($id, $values);
    $this->toolIds ??= new \WeakMap();
    $this->toolIds[$call] = $id;
    return $call;
  }

  /**
   * The declared outputs a call gave, without any key the tool leaves out.
   */
  protected function outputsOf(ToolInvocation $call): array {
    $declared = $this->container->get('plugin.manager.tool')->getDefinition($this->toolIds[$call])->getOutputDefinitions();
    return array_intersect_key($call->getResult()->getContextValues(), $declared);
  }

}
