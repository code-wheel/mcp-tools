<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Policy;

/**
 * Where the writes of a tool call go, when a site stages them.
 *
 * ToolPolicy runs every call through it when a module provides one as the
 * service mcp_tools.call_stage (mcp_tools_workspaces does, with a core
 * Workspace). The base module provides none: writes go live.
 */
interface CallStageInterface {

  /**
   * The name of the place the writes go to, or NULL when they go live.
   */
  public function target(): ?string;

  /**
   * Runs a call so that its writes are staged.
   *
   * @param callable(): mixed $call
   *   The call.
   *
   * @return mixed
   *   What the call returns.
   */
  public function run(callable $call): mixed;

}
