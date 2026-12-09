<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_structure\Service\FieldService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets how a field is shown: formatter, label, order, hidden.
 */
#[Tool(
  id: 'mcp_structure_set_field_display',
  label: new TranslatableMarkup('Set Field Display'),
  description: new TranslatableMarkup('Set how a field is shown on the page of a content type: its formatter, its label (above, inline, hidden), its place in the order, or hide it.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('Defaults to "node".'),
      required: FALSE,
      default_value: 'node',
    ),
    'bundle' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('The content type, such as "article".'),
      required: TRUE,
    ),
    'field_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field Name'),
      description: new TranslatableMarkup('The field, such as "field_image" or "body".'),
      required: TRUE,
    ),
    'view_mode' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View Mode'),
      description: new TranslatableMarkup('Defaults to "default", the full page. Another mode, such as "teaser", only when it has its own settings.'),
      required: FALSE,
      default_value: 'default',
    ),
    'formatter' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Formatter'),
      description: new TranslatableMarkup('How the value is shown, such as "string", "image" or "entity_reference_label". It has to fit the field type; a wrong one is answered with those that fit.'),
      required: FALSE,
    ),
    'settings' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Formatter settings'),
      description: new TranslatableMarkup("The formatter's own settings, as an object, e.g. {\"image_style\": \"thumbnail\"} for an image, {\"link\": true} for a reference label. A key the formatter does not have is answered with those it has."),
      required: FALSE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Where the field label is shown: above, inline, hidden or visually_hidden.'),
      required: FALSE,
    ),
    'weight' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Weight'),
      description: new TranslatableMarkup('Its place in the order. Lower comes first.'),
      required: FALSE,
    ),
    'hidden' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Hidden'),
      description: new TranslatableMarkup('True to not show the field at all. False to show it again.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'entity_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('The entity type.'),
    ),
    'bundle' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('The bundle.'),
    ),
    'view_mode' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('View Mode'),
      description: new TranslatableMarkup('The view mode.'),
    ),
    'field_name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field Name'),
      description: new TranslatableMarkup('The field, by its full name.'),
    ),
    'formatter' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Formatter'),
      description: new TranslatableMarkup('Its formatter now; empty when hidden.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Where its label is shown now; empty when hidden.'),
    ),
    'hidden' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Hidden'),
      description: new TranslatableMarkup('True when the field is not shown.'),
    ),
    'shown' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Shown'),
      description: new TranslatableMarkup('What the display shows, in order.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup("What is set, the formatter's summary, and the order."),
    ),
  ],
)]
class SetFieldDisplay extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'structure';

  /**
   * The field service.
   *
   * @var \Drupal\mcp_tools_structure\Service\FieldService
   */
  protected FieldService $fieldService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->fieldService = $container->get('mcp_tools_structure.field');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $bundle = (string) ($input['bundle'] ?? '');
    $fieldName = (string) ($input['field_name'] ?? '');
    if ($bundle === '' || $fieldName === '') {
      return ['success' => FALSE, 'error' => 'Both bundle and field_name are required.'];
    }
    $settings = [];
    foreach (['formatter', 'settings', 'label', 'weight', 'hidden'] as $key) {
      if (isset($input[$key]) && $input[$key] !== '') {
        $settings[$key] = $input[$key];
      }
    }
    return $this->fieldService->setFieldDisplay(
      (string) ($input['entity_type'] ?? '') ?: 'node',
      $bundle,
      $fieldName,
      (string) ($input['view_mode'] ?? '') ?: 'default',
      $settings,
    );
  }

}
