<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_field_group\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_field_group\Service\FieldGroupService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the field groups of a form or a display.
 */
#[Tool(
  id: 'mcp_field_group_list',
  label: new TranslatableMarkup('List Field Groups'),
  description: new TranslatableMarkup('The field groups on the edit form or the display of a content type (or other bundle), with the fields and groups each holds, and the fields in no group. mcp_field_group_set makes and changes them.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity type'),
      description: new TranslatableMarkup('The entity type, e.g. "node". Default: node.'),
      required: FALSE,
      default_value: 'node',
    ),
    'bundle' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('The content type or other bundle, e.g. "article".'),
      required: TRUE,
    ),
    'context' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Context'),
      description: new TranslatableMarkup('"form" for the edit form, "view" for how it is shown. Default: form.'),
      required: FALSE,
      default_value: 'form',
    ),
    'mode' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Mode'),
      description: new TranslatableMarkup('The form mode or view mode, e.g. "default" or "teaser". Default: default.'),
      required: FALSE,
      default_value: 'default',
    ),
  ],
  output_definitions: [
    'groups' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Groups'),
      description: new TranslatableMarkup('Each group, lightest first, with name, label, format_type, parent, children, weight and format_settings.'),
    ),
    'ungrouped' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Not in a group'),
      description: new TranslatableMarkup('The fields on this form or display that no group holds.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('The groups and the fields in none, in a sentence.'),
    ),
  ],
)]
class ListFieldGroups extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'field_group';

  /**
   * The field groups.
   */
  protected FieldGroupService $fieldGroups;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->fieldGroups = $container->get('mcp_tools_field_group.field_group');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    return $this->fieldGroups->listGroups(
      (string) ($input['entity_type'] ?? 'node'),
      (string) ($input['bundle'] ?? ''),
      (string) ($input['context'] ?? 'form'),
      (string) ($input['mode'] ?? 'default'),
    );
  }

}
