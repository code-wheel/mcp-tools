<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_views\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_views\Service\ViewsService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Changes a view after it was made: content type, sort, count, path, label.
 */
#[Tool(
  id: 'mcp_update_view',
  label: new TranslatableMarkup('Update View'),
  description: new TranslatableMarkup('Change a view that is there: the content type it lists, its sort, how many items a page shows, its page path or its label. Only what is given changes.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View ID'),
      description: new TranslatableMarkup('The machine name of the view, such as "latest_news".'),
      required: TRUE,
    ),
    'content_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Content type'),
      description: new TranslatableMarkup('Only content of this type, such as "article". An empty text takes the filter away. Content views only.'),
      required: FALSE,
    ),
    'sort' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Sort'),
      description: new TranslatableMarkup('"newest", "oldest", "title", "changed", or a field and an order such as "title_desc".'),
      required: FALSE,
    ),
    'items_per_page' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Items per page'),
      description: new TranslatableMarkup('How many items a page shows; 0 for all. A block with its own number keeps it.'),
      required: FALSE,
    ),
    'page_path' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Page path'),
      description: new TranslatableMarkup('The path of its page, such as "/news". The view needs a page display.'),
      required: FALSE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The name of the view.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View ID'),
      description: new TranslatableMarkup('The view.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Its label now.'),
    ),
    'content_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Content type'),
      description: new TranslatableMarkup('The content type it lists now; empty for all.'),
    ),
    'items_per_page' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Items per page'),
      description: new TranslatableMarkup('How many items a page shows now; 0 for all.'),
    ),
    'page_path' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Page path'),
      description: new TranslatableMarkup('The path of its page now; empty when it has none.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('What was changed, and what a display of its own keeps.'),
    ),
  ],
)]
class UpdateView extends McpToolsToolBase {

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
    $id = trim((string) ($input['id'] ?? ''));
    if ($id === '') {
      return ['success' => FALSE, 'error' => 'id is required: the machine name of the view.'];
    }
    $changes = [];
    foreach (['content_type', 'sort', 'items_per_page', 'page_path', 'label'] as $key) {
      // An empty content type takes the filter away, so it counts as given.
      if (array_key_exists($key, $input) && $input[$key] !== NULL && ($key === 'content_type' || $input[$key] !== '')) {
        $changes[$key] = $input[$key];
      }
    }
    return $this->viewsService->updateView($id, $changes);
  }

}
