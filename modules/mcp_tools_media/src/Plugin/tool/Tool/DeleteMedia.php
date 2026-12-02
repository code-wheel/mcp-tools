<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_media\Plugin\tool\Tool;

use Drupal\mcp_tools_media\Service\MediaService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\media\MediaInterface;
use Drupal\mcp_tools\Service\EntityAccess;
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
    $media = \Drupal::entityTypeManager()->getStorage('media')->load((int) ($arguments['mid'] ?? 0));
    // Made before the call is let in, so it tells nothing to a user the
    // delete would refuse: not the item's name, not what uses it.
    if (!$media instanceof MediaInterface || EntityAccess::denied($media, 'delete') !== NULL) {
      return NULL;
    }
    $usage = $this->mediaService->usedBy($media, 5);
    if ($usage['count'] === 0) {
      return NULL;
    }
    $named = [];
    foreach ($usage['items'] as $item) {
      $named[] = sprintf("'%s' (%s %s%s)", $item['label'], $item['entity_type'], $item['id'], $item['draft'] ? ', a draft' : '');
    }
    $more = $usage['count'] - $usage['hidden'] - count($named);
    $list = $named === [] ? '' : ': ' . implode(', ', $named) . ($more > 0 ? ", and $more more" : '');
    return sprintf("This deletes the media item '%s'. %s use it and would show nothing in its place%s.", $media->label(), MediaService::usageWords($usage), $list);
  }

  protected const MCP_CATEGORY = 'media';


  /**
   * The media service.
   *
   * @var \Drupal\mcp_tools_media\Service\MediaService
   */
  protected MediaService $mediaService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->mediaService = $container->get('mcp_tools_media.media');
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
