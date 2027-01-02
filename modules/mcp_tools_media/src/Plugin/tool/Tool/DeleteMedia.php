<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_media\Plugin\tool\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\mcp_tools_media\Service\MediaService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\MediaInterface;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_delete_media',
  label: new TranslatableMarkup('Delete Media'),
  description: new TranslatableMarkup('Permanently delete a media entity.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'mid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Media ID'),
      description: new TranslatableMarkup('ID of media entity to delete. DESTRUCTIVE: Permanently removes media and may break content references.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'mid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Deleted Media ID'),
      description: new TranslatableMarkup('ID of the deleted media entity.'),
    ),
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('Name of the deleted media.'),
    ),
    'bundle' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('Media type of the deleted entity.'),
    ),
    'used_by' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Used by'),
      description: new TranslatableMarkup('The content that used the item and that you may see, up to 20: entity_type, id, label, field, and draft (true where only a draft that waits used it). It now shows nothing in its place.'),
    ),
    'used_by_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Used by, count'),
      description: new TranslatableMarkup('How many pieces of content used the item, those you may not see included. At least this many where the message says so.'),
    ),
    'goes_with_it' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Went with it'),
      description: new TranslatableMarkup('A count for each kind of thing Drupal deleted along the way: menu_links, path_aliases, comments, replies, child_terms, redirects. Only the kinds there were; empty where nothing went, and where the Trash module keeps the content.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success confirmation. Associated file may be deleted if no other references.'),
    ),
  ],
)]
class DeleteMedia extends McpToolsToolBase implements AsksFirstInterface {

  /**
   * {@inheritdoc}
   *
   * The person who is asked sees what uses the item. An item nothing uses
   * gets the plain question of a destructive tool.
   */
  public function reasonToAsk(array $arguments): ?string {
    $media = $this->entityTypeManager->getStorage('media')->load((int) ($arguments['mid'] ?? 0));
    return $media instanceof MediaInterface ? $this->whereUsed->question($media) : NULL;
  }

  protected const MCP_CATEGORY = 'media';


  /**
   * The media service.
   *
   * @var \Drupal\mcp_tools_media\Service\MediaService
   */
  protected MediaService $mediaService;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Tells what uses an item, for the question before a delete.
   */
  protected WhereUsed $whereUsed;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->mediaService = $container->get('mcp_tools_media.media');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->whereUsed = $container->get('mcp_tools.where_used');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $mid = $input['mid'] ?? 0;

    if (empty($mid)) {
      return ['success' => FALSE, 'error' => 'Media ID (mid) is required.'];
    }

    return $this->mediaService->deleteMedia((int) $mid);
  }

}
