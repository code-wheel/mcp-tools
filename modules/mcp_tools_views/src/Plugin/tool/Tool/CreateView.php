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
  id: 'mcp_create_view',
  label: new TranslatableMarkup('Create View'),
  description: new TranslatableMarkup('Create a new view with optional page and block displays.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Machine Name'),
      description: new TranslatableMarkup('Unique view identifier. Lowercase, underscores only. Used in URLs and config.'),
      required: TRUE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Human-readable name shown in admin UI.'),
      required: TRUE,
    ),
    'base_table' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Base Table'),
      description: new TranslatableMarkup('Data source: node_field_data (content), users_field_data (users), taxonomy_term_field_data (terms), or the entity type (node, user, taxonomy_term). Defaults to node_field_data.'),
      required: FALSE,
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('Administrative description. Shown in views listing.'),
      required: FALSE,
    ),
    'page_path' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Page Path'),
      description: new TranslatableMarkup('URL path for page display (e.g., /my-list). Creates a page display if provided.'),
      required: FALSE,
    ),
    'block' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Create Block Display'),
      description: new TranslatableMarkup('Set true to create a block display. Place with mcp_place_block tool.'),
      required: FALSE,
    ),
    'content_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Content type'),
      description: new TranslatableMarkup('Only content of this type, such as "article". For a view of content.'),
      required: FALSE,
    ),
    'items_per_page' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Items Per Page'),
      description: new TranslatableMarkup('Number of items per page. 0 = show all. Defaults to 10.'),
      required: FALSE,
    ),
    'sort' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Sort Option'),
      description: new TranslatableMarkup('Sort order: "newest" (created DESC), "oldest" (created ASC), "title" (title ASC), "changed" (changed DESC).'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'block_plugin_id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Block plugin ID'),
      description: new TranslatableMarkup('With a block: the plugin_id to place it with mcp_place_block.'),
    ),
    'page_path' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Page path'),
      description: new TranslatableMarkup('The path of the view page, when it has one.'),
      required: FALSE,
    ),
    'id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View ID'),
      description: new TranslatableMarkup('Machine name of the created view. Use with mcp_add_view_display, mcp_enable_view, mcp_delete_view.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View Label'),
      description: new TranslatableMarkup('Human-readable view name.'),
    ),
    'base_table' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Base Table'),
      description: new TranslatableMarkup('Data source table used by this view.'),
    ),
    'displays' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Display IDs'),
      description: new TranslatableMarkup('List of created display IDs (default, page_1, block_1, etc.).'),
    ),
    'admin_path' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Admin Path'),
      description: new TranslatableMarkup('Path to edit this view in Drupal admin UI.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success confirmation or error details.'),
    ),
  ],
)]
class CreateView extends McpToolsToolBase {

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
    $id = $input['id'] ?? '';
    $label = $input['label'] ?? '';

    if (empty($id) || empty($label)) {
      return ['success' => FALSE, 'error' => 'Both id and label are required.'];
    }

    $baseTable = $input['base_table'] ?? 'node_field_data';

    $options = [];
    if (!empty($input['description'])) {
      $options['description'] = $input['description'];
    }
    if (!empty($input['page_path'])) {
      $options['page_path'] = $input['page_path'];
    }
    if (!empty($input['block'])) {
      $options['block'] = (bool) $input['block'];
    }
    // 0 is all, so a 0 counts as given.
    if (isset($input['items_per_page']) && $input['items_per_page'] !== '') {
      $options['items_per_page'] = (int) $input['items_per_page'];
    }
    if (!empty($input['sort'])) {
      $options['sort'] = $input['sort'];
    }
    if (!empty($input['content_type'])) {
      $options['content_type'] = (string) $input['content_type'];
    }

    return $this->viewsService->createView($id, $label, $baseTable, $options);
  }

}
