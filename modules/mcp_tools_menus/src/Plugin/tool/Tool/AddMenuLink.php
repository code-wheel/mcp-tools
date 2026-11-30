<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_menus\Plugin\tool\Tool;

use Drupal\mcp_tools_menus\Service\MenuManagementService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_menus_add_menu_link',
  label: new TranslatableMarkup('Add Menu Link'),
  description: new TranslatableMarkup('Add a link to a menu with optional weight, parent, and expanded settings.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'menu' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Menu'),
      description: new TranslatableMarkup('Menu machine name (e.g., "main", "footer")'),
      required: TRUE,
    ),
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('Link text'),
      required: TRUE,
    ),
    'uri' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('URI'),
      description: new TranslatableMarkup('Path (/about) or URL (https://example.com)'),
      required: TRUE,
    ),
    'weight' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Weight'),
      description: new TranslatableMarkup('Sort order (lower = higher)'),
      required: FALSE,
    ),
    'expanded' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Expanded'),
      description: new TranslatableMarkup('Show children expanded'),
      required: FALSE,
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('Tooltip text shown on hover. Optional accessibility aid.'),
      required: FALSE,
    ),
    'parent' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup("Plugin ID (plugin_id from this tool's result) of the link to nest under. Required for any child link; without it the link is top-level."),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Link ID'),
      description: new TranslatableMarkup('Menu link content entity ID. Use with mcp_menus_update_menu_link or mcp_menus_delete_menu_link.'),
    ),
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('Universally unique identifier for config export/import.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The link text as created.'),
    ),
    'menu' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Menu'),
      description: new TranslatableMarkup('Menu machine name where link was added.'),
    ),
    'plugin_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Plugin ID'),
      description: new TranslatableMarkup('Internal plugin ID (menu_link_content:UUID). Use as parent value to nest links under this one.'),
    ),
    'warning' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Warning'),
      description: new TranslatableMarkup('Set when the link points to a path of this site where nothing answers now: no page, no path alias, no file. The link is made all the same.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success confirmation or error details.'),
    ),
  ],
)]
class AddMenuLink extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'menus';


  /**
   * The menu service.
   *
   * @var \Drupal\mcp_tools_menus\Service\MenuManagementService
   */
  protected MenuManagementService $menuService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->menuService = $container->get('mcp_tools_menus.menu');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $menu = $input['menu'] ?? '';
    $title = $input['title'] ?? '';
    $uri = $input['uri'] ?? '';

    if (empty($menu) || empty($title) || empty($uri)) {
      return ['success' => FALSE, 'error' => 'Menu, title, and uri are required.'];
    }

    $options = [];
    if (isset($input['weight'])) {
      $options['weight'] = (int) $input['weight'];
    }
    if (isset($input['expanded'])) {
      $options['expanded'] = (bool) $input['expanded'];
    }
    if (!empty($input['description'])) {
      $options['description'] = $input['description'];
    }
    // 0 is a parent given, not none: it went to the top with no word.
    if (isset($input['parent']) && (string) $input['parent'] !== '') {
      $options['parent'] = $input['parent'];
    }

    return $this->menuService->addMenuLink($menu, $title, $uri, $options);
  }

}
