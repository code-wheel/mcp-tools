<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_jsonapi\Plugin\tool\Tool;

use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_jsonapi\Service\JsonApiService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Delete an entity via JSON:API.
 */
#[Tool(
  id: 'mcp_jsonapi_delete_entity',
  label: new TranslatableMarkup('JSON:API Delete Entity'),
  description: new TranslatableMarkup('Delete an entity by UUID. This action is permanent and cannot be undone.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('Entity type machine name (e.g., "node", "taxonomy_term", "media").'),
      required: TRUE,
    ),
    'uuid' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The entity UUID to delete. Use mcp_jsonapi_list_entities or mcp_jsonapi_get_entity to find UUIDs.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'deleted' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Deleted'),
      description: new TranslatableMarkup('Whether the entity was deleted successfully.'),
    ),
    'entity_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup('The deleted entity type ID.'),
    ),
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The deleted entity UUID.'),
    ),
    'id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Entity ID'),
      description: new TranslatableMarkup('The deleted entity numeric ID.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The deleted entity label.'),
    ),
    'used_by' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Used by'),
      description: new TranslatableMarkup('The content that pointed at what was deleted and that you may see, up to 20: entity_type, id, label, field, and draft (true where only a draft that waits used it). It now shows nothing, or a link to nowhere, in its place.'),
    ),
    'used_by_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Used by, count'),
      description: new TranslatableMarkup('How many pieces of content used it, those you may not see included.'),
    ),
    'goes_with_it' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Went with it'),
      description: new TranslatableMarkup('A count for each kind of thing Drupal deleted along the way: menu_links, path_aliases, comments, replies, child_terms, redirects. Only the kinds there were; empty where nothing went, and where the Trash module keeps the content.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('Success or error message.'),
    ),
  ],
)]
class DeleteEntity extends McpToolsToolBase implements AsksFirstInterface {

  /**
   * {@inheritdoc}
   *
   * What uses the content and what goes with it, for the person who is
   * asked.
   */
  public function reasonToAsk(array $arguments): ?string {
    $entity = $this->jsonApiService->deletable((string) ($arguments['entity_type'] ?? ''), (string) ($arguments['uuid'] ?? ''));
    return $entity !== NULL ? $this->whereUsed->question($entity) : NULL;
  }

  protected const MCP_CATEGORY = 'jsonapi';

  /**
   * The json api service.
   *
   * @var \Drupal\mcp_tools_jsonapi\Service\JsonApiService
   */
  protected JsonApiService $jsonApiService;

  /**
   * Tells what uses an item, for the question before a delete.
   */
  protected WhereUsed $whereUsed;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->jsonApiService = $container->get('mcp_tools_jsonapi.service');
    $instance->whereUsed = $container->get('mcp_tools.where_used');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $entityType = $input['entity_type'] ?? '';
    $uuid = $input['uuid'] ?? '';

    if (empty($entityType) || empty($uuid)) {
      return ['success' => FALSE, 'error' => 'Both entity_type and uuid are required.'];
    }

    return $this->jsonApiService->deleteEntity($entityType, $uuid);
  }

}
