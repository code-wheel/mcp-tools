<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Tool;

/**
 * A tool that reaches other tools: find, describe or run them by name.
 *
 * The gateway's three as Tool API tools, for a server that serves Tool API
 * tools one by one (MCP Server's Tool Bridge). Never offered where the
 * gateway has tools of its own (MCP Tools' own server, Drupal AI's function
 * calls), and never among the tools it reaches: a run of the run tool would
 * call itself (OtherModules::offered()).
 */
interface GatewayToolInterface {
}
