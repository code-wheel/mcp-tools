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
  id: 'mcp_metatag_set_entity',
  label: new TranslatableMarkup('Set Entity Metatags'),
  description: new TranslatableMarkup('Set metatags on a specific entity (node, term, user, etc.).'),
  operation: ToolOperation::Write,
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
    'tags' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Metatags'),
      description: new TranslatableMarkup('Object of metatag key-value pairs (e.g., {"title": "My Page", "description": "Page description"}).'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version whose tags to set, such as fr. Default: the source language. Tags of a field that is not translatable are the same in every language.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version the tags are of.'),
    ),
    'entity_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('The entity type updated.'),
    ),
    'entity_id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Entity ID'),
      description: new TranslatableMarkup('The entity ID updated.'),
    ),
    'entity_label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Label'),
      description: new TranslatableMarkup('Title or name of the updated entity.'),
    ),
    'tags_updated' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Tags Updated'),
      description: new TranslatableMarkup('List of metatag keys that were set or modified. Use mcp_metatag_get_entity to verify the changes.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Human-readable confirmation of the metatag update.'),
    ),
  ],
)]
class SetEntityMetatags extends McpToolsToolBase {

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
    $tags = $input['tags'] ?? [];

    if (empty($entityType) || empty($entityId)) {
      return ['success' => FALSE, 'error' => 'Both entity_type and entity_id are required.'];
    }

    if (empty($tags)) {
      return ['success' => FALSE, 'error' => 'At least one metatag must be provided in the tags parameter.'];
    }

    $language = isset($input['language']) && $input['language'] !== '' ? (string) $input['language'] : NULL;
    return $this->metatagService->setEntityMetatags($entityType, (int) $entityId, $tags, $language);
  }

}
