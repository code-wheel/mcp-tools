<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_content\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_content\Service\ContentService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The markup a text holds for a media item or a link to content.
 */
#[Tool(
  id: 'mcp_content_embed_markup',
  label: new TranslatableMarkup('Embed Markup'),
  description: new TranslatableMarkup('The markup to put in a formatted text for a media item (as the editor embeds it) or a link to content, for an item that is there and that the user may see. With format, says whether that text format shows a media embed. Put it in with mcp_content_edit_text.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity type'),
      description: new TranslatableMarkup('media or node.'),
      required: TRUE,
    ),
    'id' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('ID'),
      description: new TranslatableMarkup('The id of the media item or the node.'),
      required: TRUE,
    ),
    'format' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Text format'),
      description: new TranslatableMarkup('The text format of the field it goes in, such as basic_html: the answer says whether it shows a media embed.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'markup' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Markup'),
      description: new TranslatableMarkup('What to put in the text.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The name of the media item or the title of the node.'),
    ),
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The uuid of the item, which a media embed names.'),
    ),
  ],
)]
class EmbedMarkup extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'content';

  /**
   * The content service.
   */
  protected ContentService $contentService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->contentService = $container->get('mcp_tools_content.content');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $format = isset($input['format']) ? (string) $input['format'] : NULL;
    return $this->contentService->embedMarkup((string) ($input['entity_type'] ?? ''), (int) ($input['id'] ?? 0), $format);
  }

}
