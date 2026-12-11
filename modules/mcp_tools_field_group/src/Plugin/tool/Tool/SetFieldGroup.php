<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_field_group\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_field_group\Service\FieldGroupService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes or changes a field group on a form or a display.
 */
#[Tool(
  id: 'mcp_field_group_set',
  label: new TranslatableMarkup('Set Field Group'),
  description: new TranslatableMarkup('Make or change a field group on the edit form or the display of a content type (or other bundle): a details, fieldset or tabs that holds fields and other groups. A tab goes in a tabs group. A field is held by one group: put in another, it leaves the first. Only fields shown on that form or display can be grouped. mcp_field_group_list shows the groups.'),
  operation: ToolOperation::Write,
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
    'group_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Group name'),
      description: new TranslatableMarkup('The group\'s machine name, e.g. "group_seo" ("group_" is added when it is left out). A name that is there changes that group.'),
      required: TRUE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The label shown on the group, e.g. "SEO".'),
      required: FALSE,
    ),
    'format_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Format'),
      description: new TranslatableMarkup('How the group is shown: "details" (can open and close), "fieldset", "tabs" (holds tab groups), "tab", "html_element", or "details_sidebar". Default for a new group: details.'),
      required: FALSE,
    ),
    'children' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Children'),
      description: new TranslatableMarkup('The fields and groups it holds, e.g. ["field_seo_title", "field_seo_text"]. Replaces what it held. Their weights, not this list, decide the order they are shown in.'),
      required: FALSE,
    ),
    'parent' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup('The group it goes in, e.g. "group_tabs" for a tab; empty for none.'),
      required: FALSE,
    ),
    'weight' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Weight'),
      description: new TranslatableMarkup('Its place among the fields and groups at its level; lower comes first.'),
      required: FALSE,
    ),
    'format_settings' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Format settings'),
      description: new TranslatableMarkup('Settings of the format, e.g. {"open": true} for details, {"description": "..."}, {"classes": "one two"}, {"id": "..."}. Settings it does not set are kept; on a change of format, those both formats have. A setting the format does not have is refused with the ones it has.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'group' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Group'),
      description: new TranslatableMarkup("The group's machine name."),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup("The group's label."),
    ),
    'format_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Format'),
      description: new TranslatableMarkup("The group's format."),
    ),
    'children' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Children'),
      description: new TranslatableMarkup('The fields and groups it holds.'),
    ),
    'parent' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup('The group it is in; empty for none.'),
    ),
    'groups' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Groups'),
      description: new TranslatableMarkup('Every group of this form or display, by name.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('What was made or changed, and any field that left another group.'),
    ),
  ],
)]
class SetFieldGroup extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'field_group';

  /**
   * A display's settings: config, which config-only mode allows.
   */
  protected const MCP_WRITE_KIND = AccessManager::WRITE_KIND_CONFIG;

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
    $settings = array_filter(
      array_intersect_key($input, array_flip(['label', 'format_type', 'children', 'parent', 'weight', 'format_settings'])),
      static fn ($value): bool => $value !== NULL,
    );
    return $this->fieldGroups->setGroup(
      (string) ($input['entity_type'] ?? 'node'),
      (string) ($input['bundle'] ?? ''),
      (string) ($input['context'] ?? 'form'),
      (string) ($input['mode'] ?? 'default'),
      (string) ($input['group_name'] ?? ''),
      $settings,
    );
  }

}
