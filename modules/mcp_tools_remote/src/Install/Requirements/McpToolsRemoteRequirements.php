<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Mcp\Sdk;

/**
 * Whether the MCP SDK is there: at install time, and on the status report.
 */
final class McpToolsRemoteRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    // This module can be installed in the same step as mcp_tools, for
    // example with "drush en mcp_tools mcp_tools_remote". The classes of
    // mcp_tools cannot be autoloaded then, so the one this check needs is
    // loaded from its file. 1.0.0-beta19 stopped here with "Class not found".
    if (!class_exists(Sdk::class)) {
      require_once dirname(__DIR__, 5) . '/src/Mcp/Sdk.php';
    }
    if (Sdk::serverClass() !== NULL) {
      return [];
    }
    return [
      'mcp_tools_remote_sdk' => [
        'title' => new TranslatableMarkup('MCP SDK (mcp/sdk)'),
        'value' => new TranslatableMarkup('Missing'),
        'description' => new TranslatableMarkup('The MCP Tools Remote Server module requires the Model Context Protocol PHP SDK. Run: <code>@command</code>.', ['@command' => Sdk::INSTALL_COMMAND]),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
