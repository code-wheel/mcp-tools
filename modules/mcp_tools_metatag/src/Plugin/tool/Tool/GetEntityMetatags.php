<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_metatag\Plugin\tool\Tool;

use Drupal\mcp_tools_metatag\Service\MetatagService;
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
  id: 'mcp_metatag_get_entity',
  label: new TranslatableMarkup('Get Entity Metatags'),
  description: new TranslatableMarkup('Get metatags for a specific entity (node, term, user, etc.).'),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('The entity type (e.g., "node", "taxonomy_term", "user").'),
      required: TRUE,
    ),
    'entity_id' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Entity ID'),
      description: new TranslatableMarkup('The entity ID.'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version whose tags to read, such as fr. Default: the source language.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version the tags are of.'),
    ),
    'metatag_field' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Metatag field'),
      description: new TranslatableMarkup('The field that holds the tags.'),
      required: FALSE,
    ),
    'has_metatag_field' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Has a metatag field'),
      description: new TranslatableMarkup('FALSE when the entity has no metatag field: then it has no tags of its own.'),
      required: FALSE,
    ),
    'entity_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('The entity type queried (e.g., "node", "taxonomy_term").'),
    ),
    'entity_id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Entity ID'),
      description: new TranslatableMarkup('The entity ID queried.'),
    ),
    'entity_label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Label'),
      description: new TranslatableMarkup('Title or name of the entity for identification.'),
    ),
    'stored_tags' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Stored Metatags'),
      description: new TranslatableMarkup('Metatags explicitly set on this entity. Keys are tag names (e.g., "title", "description"). Use mcp_metatag_set_entity to modify.'),
    ),
    'computed_tags' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Computed Metatags'),
      description: new TranslatableMarkup('Final metatag values with tokens resolved and defaults applied. These appear in the HTML output.'),
    ),
  ],
)]
class GetEntityMetatags extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'metatag';


  /**
   * The metatag service.
   *
   * @var \Drupal\mcp_tools_metatag\Service\MetatagService
   */
  protected MetatagService $metatagService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->metatagService = $container->get('mcp_tools_metatag.metatag');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $entityType = $input['entity_type'] ?? '';
    $entityId = $input['entity_id'] ?? 0;

    if (empty($entityType) || empty($entityId)) {
      return ['success' => FALSE, 'error' => 'Both entity_type and entity_id are required.'];
    }

    $language = isset($input['language']) && $input['language'] !== '' ? (string) $input['language'] : NULL;
    return $this->metatagService->getEntityMetatags($entityType, (int) $entityId, $language);
  }

}
