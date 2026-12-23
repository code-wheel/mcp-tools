<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_stdio\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\mcp_tools_stdio\Install\Requirements\McpToolsStdioRequirements;

/**
 * The status report lines of MCP Tools STDIO Server.
 */
final class McpToolsStdioRequirementsHooks {

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    return McpToolsStdioRequirements::getRequirements();
  }

}
