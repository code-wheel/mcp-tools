<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_layout_builder\Plugin\tool\Tool;

use Drupal\mcp_tools_layout_builder\Service\LayoutBuilderService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_layout_get',
  label: new TranslatableMarkup('Get Layout'),
  description: new TranslatableMarkup('Get the default layout sections for a content type.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('Entity type to get layout for. Defaults to "node".'),
      required: FALSE,
      default_value: 'node',
    ),
    'bundle' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle/Content Type'),
      description: new TranslatableMarkup('Machine name of the content type (e.g., "article", "page").'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'entity_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('The entity type queried.'),
    ),
    'bundle' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('The bundle queried.'),
    ),
    'layout_builder_enabled' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Layout Builder Enabled'),
      description: new TranslatableMarkup('Whether Layout Builder is enabled for this bundle.'),
    ),
    'allow_custom_layouts' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Allow Custom Layouts'),
      description: new TranslatableMarkup('Whether per-entity layout overrides are allowed.'),
    ),
    'sections' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Layout Sections'),
      description: new TranslatableMarkup('Array of sections with delta, layout_id, layout_settings, and components.'),
    ),
    'section_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Section Count'),
      description: new TranslatableMarkup('Number of sections in the layout.'),
    ),
  ],
)]
class GetLayout extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'layout_builder';

  protected const DRUPAL_PERMISSIONS = ['configure any layout'];


  /**
   * The layout builder service.
   *
   * @var \Drupal\mcp_tools_layout_builder\Service\LayoutBuilderService
   */
  protected LayoutBuilderService $layoutBuilderService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->layoutBuilderService = $container->get('mcp_tools_layout_builder.layout_builder');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $entityType = $input['entity_type'] ?? 'node';
    $bundle = $input['bundle'] ?? '';

    if (empty($bundle)) {
      return ['success' => FALSE, 'error' => 'Bundle (content type) is required.'];
    }

    // And the page it is on, as the routes of Layout Builder's defaults.
    if (($denied = EntityAccess::permissionDenied("administer $entityType display", "read the layout of $entityType")) !== NULL) {
      return $denied;
    }

    return $this->layoutBuilderService->getLayout($entityType, $bundle);
  }

}
