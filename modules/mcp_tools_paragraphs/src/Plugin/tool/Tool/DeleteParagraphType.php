<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_paragraphs\Plugin\tool\Tool;

use Drupal\mcp_tools_paragraphs\Service\ParagraphsService;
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
  id: 'mcp_paragraphs_delete_type',
  label: new TranslatableMarkup('Delete Paragraph Type'),
  description: new TranslatableMarkup('Delete a paragraph type that no paragraph uses. A type in use is refused, as the form of Paragraphs refuses it.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Paragraph Type ID'),
      description: new TranslatableMarkup('Machine name of the paragraph type to delete. Use mcp_paragraphs_list_types to see available types.'),
      required: TRUE,
    ),
    'force' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Force Delete'),
      description: new TranslatableMarkup('Kept for older callers: a type in use is refused with it too.'),
      required: FALSE,
      default_value: FALSE,
    ),
  ],
  output_definitions: [
    'id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Deleted Paragraph Type ID'),
      description: new TranslatableMarkup('Machine name of the deleted paragraph type. Use mcp_paragraphs_create_type to recreate if needed.'),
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
      description: new TranslatableMarkup('Human-readable confirmation of the deletion. WARNING: This operation cannot be undone.'),
    ),
  ],
)]
class DeleteParagraphType extends McpToolsToolBase implements AsksFirstInterface {

  use AsksWhatGoesWithConfigTrait;

  /**
   * {@inheritdoc}
   */
  protected function configToDelete(array $arguments): ?ConfigEntityInterface {
    return self::configEntity('paragraphs_type', $arguments['id'] ?? NULL);
  }

  protected const MCP_CATEGORY = 'paragraphs';


  /**
   * The paragraphs service.
   *
   * @var \Drupal\mcp_tools_paragraphs\Service\ParagraphsService
   */
  protected ParagraphsService $paragraphsService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->paragraphsService = $container->get('mcp_tools_paragraphs.paragraphs');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $id = $input['id'] ?? '';
    if (empty($id)) {
      return ['success' => FALSE, 'error' => 'Paragraph type id is required.'];
    }

    return $this->paragraphsService->deleteParagraphType($id, $input['force'] ?? FALSE);
  }

}
