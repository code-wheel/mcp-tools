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
 * Sets how a field is edited: widget, its settings, order, hidden.
 */
#[Tool(
  id: 'mcp_structure_set_field_widget',
  label: new TranslatableMarkup('Set Field Widget'),
  description: new TranslatableMarkup('Set how a field is edited on the form of a content type: its widget (such as a select list or checkboxes), the widget settings, its place in the order, or hide it from the form.'),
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
    'form_mode' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Form Mode'),
      description: new TranslatableMarkup('Defaults to "default", the edit form. Another mode only when it has its own settings.'),
      required: FALSE,
      default_value: 'default',
    ),
    'widget' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Widget'),
      description: new TranslatableMarkup('How the value is entered, such as "options_select", "options_buttons" or "entity_reference_autocomplete". It has to fit the field type; a wrong one is answered with those that fit.'),
      required: FALSE,
    ),
    'settings' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Widget settings'),
      description: new TranslatableMarkup("The widget's own settings, as an object, e.g. {\"placeholder\": \"Your name\", \"size\": 40} for a text field. A key the widget does not have is answered with those it has."),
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
      description: new TranslatableMarkup('True to leave the field off the form. False to put it back. A required field with no default value cannot be hidden.'),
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
    'form_mode' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Form Mode'),
      description: new TranslatableMarkup('The form mode.'),
    ),
    'field_name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field Name'),
      description: new TranslatableMarkup('The field, by its full name.'),
    ),
    'widget' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Widget'),
      description: new TranslatableMarkup('Its widget now; empty when hidden.'),
    ),
    'hidden' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Hidden'),
      description: new TranslatableMarkup('True when the field is not on the form.'),
    ),
    'order' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Order'),
      description: new TranslatableMarkup('The fields on the form, in order.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup("What is set, the widget's summary, and the order."),
    ),
  ],
)]
class SetFieldWidget extends McpToolsToolBase {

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
    foreach (['widget', 'settings', 'weight', 'hidden'] as $key) {
      if (isset($input[$key]) && $input[$key] !== '') {
        $settings[$key] = $input[$key];
      }
    }
    return $this->fieldService->setFieldWidget(
      (string) ($input['entity_type'] ?? '') ?: 'node',
      $bundle,
      $fieldName,
      (string) ($input['form_mode'] ?? '') ?: 'default',
      $settings,
    );
  }

}
