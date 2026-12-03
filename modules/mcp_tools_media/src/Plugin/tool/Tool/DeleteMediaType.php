<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_media\Plugin\tool\Tool;

use Drupal\mcp_tools_media\Service\MediaService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\AsksWhatGoesWithConfigTrait;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_delete_media_type',
  label: new TranslatableMarkup('Delete Media Type'),
  description: new TranslatableMarkup('Delete an existing media type.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Media Type ID'),
      description: new TranslatableMarkup('Machine name of media type to delete. DESTRUCTIVE: All media of this type must be deleted first.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Deleted Media Type ID'),
      description: new TranslatableMarkup('Machine name of the deleted media type.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Human-readable name of the deleted type.'),
    ),
    'also_deleted' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Also deleted'),
      description: new TranslatableMarkup('Names of other config Drupal deleted because it depended on what was deleted, such as a placed block of a view or a view that lists a content type. Empty where nothing else went.'),
    ),
    'changed' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Changed'),
      description: new TranslatableMarkup('Names of config Drupal changed so that it goes on without what was deleted. Empty where nothing changed.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success confirmation. Fields and config are also removed.'),
    ),
  ],
)]
class DeleteMediaType extends McpToolsToolBase implements AsksFirstInterface {

  use AsksWhatGoesWithConfigTrait;

  /**
   * {@inheritdoc}
   */
  protected function configToDelete(array $arguments): ?ConfigEntityInterface {
    return self::configEntity('media_type', $arguments['id'] ?? NULL);
  }

  protected const MCP_CATEGORY = 'media';
  protected const MCP_WRITE_KIND = 'config';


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
    $id = $input['id'] ?? '';

    if (empty($id)) {
      return ['success' => FALSE, 'error' => 'Media type ID is required.'];
    }

    return $this->mediaService->deleteMediaType($id);
  }

}
