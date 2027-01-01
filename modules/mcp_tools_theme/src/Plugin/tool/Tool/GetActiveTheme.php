<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_theme\Plugin\tool\Tool;

use Drupal\mcp_tools_theme\Service\ThemeService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_theme_get_active',
  label: new TranslatableMarkup('Get Active Theme'),
  description: new TranslatableMarkup('Get information about the current active theme, default theme, and admin theme.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'active_theme' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Active Theme'),
      description: new TranslatableMarkup('Machine name of the currently active theme for the current context (may differ from default on admin pages).'),
    ),
    'default_theme' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Default Theme'),
      description: new TranslatableMarkup('Machine name of the default frontend theme. Use mcp_theme_set_default to change.'),
    ),
    'admin_theme' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Admin Theme'),
      description: new TranslatableMarkup('Machine name of the admin theme. Use mcp_theme_set_admin to change.'),
    ),
    'active_theme_info' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Active Theme Info'),
      description: new TranslatableMarkup('Detailed info about active theme: label, version, base_theme, regions, and libraries. Use mcp_theme_get_settings for configuration.'),
    ),
  ],
)]
class GetActiveTheme extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'theme';

  protected const DRUPAL_PERMISSIONS = ['administer themes', 'administer blocks'];


  /**
   * The theme service.
   *
   * @var \Drupal\mcp_tools_theme\Service\ThemeService
   */
  protected ThemeService $themeService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->themeService = $container->get('mcp_tools_theme.theme');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    return $this->themeService->getActiveTheme();
  }

}
