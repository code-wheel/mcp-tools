<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Plugin\tool\Tool;

use Drupal\mcp_tools_structure\Service\ContentTypeService;
use Drupal\mcp_tools_structure\Service\FieldService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Scaffold a complete content type with fields in one operation.
 */
#[Tool(
  id: 'mcp_structure_scaffold_content_type',
  label: new TranslatableMarkup('Scaffold Content Type'),
  description: new TranslatableMarkup('Create a content type with multiple fields in a single operation. Reduces round-trips compared to calling mcp_structure_create_content_type + mcp_structure_add_field multiple times. Includes common defaults like title, body, and specified custom fields.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Machine Name'),
      description: new TranslatableMarkup('Machine name for the content type (e.g., "blog_post", "product"). Lowercase letters, numbers, underscores only. Max 32 characters.'),
      required: TRUE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Human-readable name (e.g., "Blog Post", "Product").'),
      required: TRUE,
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('Description of the content type shown to content editors.'),
      required: FALSE,
    ),
    'fields' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Fields'),
      description: new TranslatableMarkup('Array of field definitions. Each field: {"name": "field_name", "type": "string|string_long|text|text_long|text_with_summary|integer|decimal|float|boolean|email|link|datetime|date|timestamp|image|file|entity_reference|paragraphs|list_string|list_integer", "label": "Field Label", "required": false, "cardinality": 1, "description": "Help text"}. string and string_long are plain text, text and text_long are formatted. For entity_reference: add "target_type": "node|taxonomy_term|user|media", and "target_bundles": ["topics"] to allow only those bundles. For paragraphs (a field that holds paragraphs): "target_bundles" names the paragraph types. For list_string and list_integer: add "allowed_values": ["option1", "option2"].'),
      required: FALSE,
    ),
    'include_body' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Include Body Field'),
      description: new TranslatableMarkup('Add the standard body field with summary. Defaults to TRUE.'),
      required: FALSE,
      default_value: TRUE,
    ),
  ],
  output_definitions: [
    'content_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Content Type'),
      description: new TranslatableMarkup('Machine name of the created content type.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Human-readable name of the content type.'),
    ),
    'fields_created' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Fields Created'),
      description: new TranslatableMarkup('List of field machine names that were created.'),
    ),
    'fields_failed' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Fields Failed'),
      description: new TranslatableMarkup('List of fields that failed to create with error messages.'),
    ),
    'admin_path' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Admin Path'),
      description: new TranslatableMarkup('Path to manage the content type in admin UI.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Summary of what was created.'),
    ),
  ],
)]
class ScaffoldContentType extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'structure';

  /**
   * The content type service.
   *
   * @var \Drupal\mcp_tools_structure\Service\ContentTypeService
   */
  protected ContentTypeService $contentTypeService;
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
    $instance->contentTypeService = $container->get('mcp_tools_structure.content_type');
    $instance->fieldService = $container->get('mcp_tools_structure.field');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $id = $input['id'] ?? '';
    $label = $input['label'] ?? '';
    $description = $input['description'] ?? '';
    $fields = $input['fields'] ?? [];
    $includeBody = $input['include_body'] ?? TRUE;

    if (empty($id)) {
      return ['success' => FALSE, 'error' => 'Machine name (id) is required.'];
    }

    if (empty($label)) {
      return ['success' => FALSE, 'error' => 'Label is required.'];
    }

    // A key scaffold does not take was dropped without a word, so a model
    // went on as if a default value or a setting was there.
    $keys = [
      'name', 'type', 'label', 'required', 'cardinality', 'description',
      'target_type', 'target_bundles', 'allowed_values',
    ];
    foreach ($fields as $field) {
      $unknown = is_array($field) ? array_diff(array_keys($field), $keys) : [];
      if ($unknown !== []) {
        $name = (string) ($field['name'] ?? '(unnamed)');
        return [
          'success' => FALSE,
          'error' => "The field '$name' has keys this tool does not take: " . implode(', ', $unknown) . '. It takes ' . implode(', ', $keys) . '. Nothing was made.',
        ];
      }
      // Before the type is made: a field that takes no value fails later.
      if (is_array($field) && ($wrong = FieldService::cardinalityError($field['cardinality'] ?? NULL)) !== NULL) {
        return ['success' => FALSE, 'error' => "The field '" . ($field['name'] ?? '(unnamed)') . "': $wrong"];
      }
    }

    // Step 1: Create the content type, with core's body field if requested.
    $typeResult = $this->contentTypeService->createContentType($id, $label, [
      'description' => $description,
      'create_body' => (bool) $includeBody,
    ]);
    if (!($typeResult['success'] ?? FALSE)) {
      return $typeResult;
    }

    $fieldsCreated = $includeBody ? ['body'] : [];
    $fieldsFailed = [];

    // Step 2: Add custom fields.
    foreach ($fields as $field) {
      $fieldName = $field['name'] ?? '';
      $fieldType = $field['type'] ?? 'string';
      $fieldLabel = $field['label'] ?? ucfirst(str_replace('_', ' ', $fieldName));

      if (empty($fieldName)) {
        $fieldsFailed[] = ['field' => '(unnamed)', 'error' => 'Field name is required'];
        continue;
      }

      // FieldService::addField() takes these as one $options array.
      $options = array_intersect_key($field, array_flip(array_diff($keys, ['name', 'type', 'label'])));

      $fieldResult = $this->fieldService->addField('node', $id, $fieldName, $fieldType, $fieldLabel, $options);

      if ($fieldResult['success'] ?? FALSE) {
        $fieldsCreated[] = $fieldName;
      }
      else {
        $fieldsFailed[] = ['field' => $fieldName, 'error' => $fieldResult['error'] ?? 'Unknown error'];
      }
    }

    $totalFields = count($fieldsCreated);
    $failedCount = count($fieldsFailed);

    $message = "Created content type '$label' ($id) with $totalFields fields.";
    if ($failedCount > 0) {
      $message .= " $failedCount fields failed to create.";
    }

    return [
      'success' => TRUE,
      'data' => [
        'content_type' => $id,
        'label' => $label,
        'fields_created' => $fieldsCreated,
        'fields_failed' => $fieldsFailed,
        'admin_path' => "/admin/structure/types/manage/$id/fields",
        'message' => $message,
      ],
    ];
  }

}
