<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\mcp_tools_ai\Plugin\AiFunctionCall\ToolApiFunctionCall;

/**
 * The hooks of MCP Tools - AI Function Calls.
 *
 * Drupal 11.1 and later call these. Drupal 10 calls the #[LegacyHook]
 * function in mcp_tools_ai.module, which hands the work to this class.
 */
final class McpToolsAiHooks {

  /**
   * Implements hook_ai_function_call_info_alter().
   *
   * Tool API's own AI connector (tool_ai_connector) makes a function call
   * of every Tool API tool and runs it through Tool API's runner: past the
   * site's rules (write limits, the audit line, staging in a workspace,
   * the operations opened to Drupal AI). Its runner is a final class that
   * nothing can stand in front of, so its calls run through ours instead:
   * the same names for the agents that use them, and the tools this site
   * does not open to Drupal AI are not offered there either.
   */
  #[Hook('ai_function_call_info_alter')]
  public function aiFunctionCallInfoAlter(array &$definitions): void {
    foreach (array_keys($definitions) as $id) {
      if (!str_starts_with((string) $id, 'tool:')) {
        continue;
      }
      $ours = $definitions['mcp_tools_tool:' . substr((string) $id, 5)] ?? NULL;
      if (!is_array($ours) || ($ours['class'] ?? NULL) !== ToolApiFunctionCall::class) {
        unset($definitions[$id]);
        continue;
      }
      $theirs = $definitions[$id];
      $definitions[$id] = [
        'id' => $id,
        'function_name' => $theirs['function_name'] ?? $ours['function_name'],
        'group' => $theirs['group'] ?? $ours['group'],
        'provider' => $theirs['provider'] ?? $ours['provider'] ?? 'mcp_tools_ai',
      ] + $ours;
    }
  }

}
