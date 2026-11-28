<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_views\Plugin\tool\Tool;

use Drupal\mcp_tools_views\Service\ViewsService;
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
  id: 'mcp_add_view_display',
  label: new TranslatableMarkup('Add View Display'),
  description: new TranslatableMarkup('Add a display (page, block, feed) to an existing view.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'view_id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View Machine Name'),
      description: new TranslatableMarkup('ID of existing view to add display to. Get from mcp_create_view or views listing.'),
      required: TRUE,
    ),
    'display_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Display Type (page, block, feed)'),
      description: new TranslatableMarkup('Display type: "page" (URL path), "block" (placeable block), "feed" (RSS/Atom), "attachment" or "embed".'),
      required: TRUE,
    ),
    'path' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Page Path (for page displays)'),
      description: new TranslatableMarkup('URL path for page displays (e.g., /articles). Required for page type.'),
      required: FALSE,
    ),
    'title' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Display Title'),
      description: new TranslatableMarkup('Title shown at top of display. Overrides view default.'),
      required: FALSE,
    ),
    'items_per_page' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Items Per Page'),
      description: new TranslatableMarkup('Number of items to show. 0 = all. Overrides view default.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'block_plugin_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Block plugin ID'),
      description: new TranslatableMarkup('With a block: the plugin_id to place it with mcp_place_block.'),
    ),
    'view_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View ID'),
      description: new TranslatableMarkup('Machine name of the view.'),
    ),
    'display_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Display ID'),
      description: new TranslatableMarkup('ID of created display (page_1, block_1, feed_1, etc.). Use to configure or remove.'),
    ),
    'display_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Display Type'),
      description: new TranslatableMarkup('Type of display created.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success confirmation or error details.'),
    ),
  ],
)]
class AddViewDisplay extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'views';


  /**
   * The views service.
   *
   * @var \Drupal\mcp_tools_views\Service\ViewsService
   */
  protected ViewsService $viewsService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->viewsService = $container->get('mcp_tools_views.views');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $viewId = $input['view_id'] ?? '';
    $displayType = $input['display_type'] ?? '';

    if (empty($viewId) || empty($displayType)) {
      return ['success' => FALSE, 'error' => 'Both view_id and display_type are required.'];
    }

    $options = [];
    if (!empty($input['path'])) {
      $options['path'] = $input['path'];
    }
    if (!empty($input['title'])) {
      $options['title'] = $input['title'];
    }
    // 0 is all, so a 0 counts as given.
    if (isset($input['items_per_page']) && $input['items_per_page'] !== '') {
      $options['items_per_page'] = (int) $input['items_per_page'];
    }

    return $this->viewsService->addDisplay($viewId, $displayType, $options);
  }

}
