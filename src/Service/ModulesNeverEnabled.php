<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

/**
 * Modules that are never enabled through MCP, by any tool.
 *
 * Enabling a module (mcp_config_enable_module) and applying a recipe
 * (mcp_recipes_apply, a recipe's install lists) both hold to it, whether
 * the module is in the codebase or not. Not every risky module: those an
 * agent could use to widen its own tools or rules, to open another way in
 * around MCP Tools' rules, to run code, to read the site's secrets or to act
 * as another user. Each with why.
 */
final class ModulesNeverEnabled {

  /**
   * By name, with why.
   */
  public const LIST = [
    'devel' => 'it runs PHP and shows the site\'s settings and secrets',
    'devel_php' => 'it runs PHP typed into a form',
    'devel_generate' => 'it makes and deletes content in bulk',
    'php' => 'it runs PHP written in content',
    'views_php' => 'it runs PHP written in views',
    'webprofiler' => 'it shows every request, database query and setting of the site',
    'masquerade' => 'it lets a user act as another user',
    'backup_migrate' => 'it makes copies of the database to download',
    'jsonapi' => 'it opens a web API that an AI client\'s login could use outside MCP Tools\' rules (scopes, limits, the audit log); opening one is the user\'s to decide',
    'rest' => 'it opens a web API that an AI client\'s login could use outside MCP Tools\' rules (scopes, limits, the audit log); opening one is the user\'s to decide',
    'graphql' => 'it opens a web API that an AI client\'s login could use outside MCP Tools\' rules (scopes, limits, the audit log); opening one is the user\'s to decide',
  ];

  /**
   * Why a module is never enabled through MCP, or NULL.
   *
   * @param string $module
   *   The module's machine name.
   *
   * @return string|null
   *   A plain clause ("it runs PHP ..."), or NULL.
   */
  public static function why(string $module): ?string {
    if ($module === 'mcp_tools' || str_starts_with($module, 'mcp_tools_')) {
      return "MCP Tools' own modules are the user's to enable (drush mcp-tools:setup), so an agent does not widen its own tools or change its own rules";
    }
    if (in_array($module, ['mcp', 'mcp_server', 'tool_ai_connector'], TRUE) || str_starts_with($module, 'mcp_server_')) {
      return "it opens another way in for AI clients, around MCP Tools' rules; that is the user's to decide";
    }
    return self::LIST[$module] ?? NULL;
  }

}
