<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_blocks\Plugin\tool\Tool;

use Drupal\mcp_tools_blocks\Service\BlockService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_list_available_blocks',
  label: new TranslatableMarkup('List Available Blocks'),
  description: new TranslatableMarkup('List the block plugins that can be placed, all or those a word finds, and the regions of a theme to place them in.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'query' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Search'),
      description: new TranslatableMarkup('Only the blocks whose plugin_id, label or category has this word, such as "menu" or "views".'),
      required: FALSE,
    ),
    'theme' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Theme'),
      description: new TranslatableMarkup('Also give the regions of this theme, to place a block in. Default: no regions.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'blocks' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Available Blocks'),
      description: new TranslatableMarkup('Array of block plugins with plugin_id, label, category, and provider. Use plugin_id in mcp_place_block.'),
    ),
    'count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Block Count'),
      description: new TranslatableMarkup('How many blocks are listed.'),
    ),
    'regions' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Regions'),
      description: new TranslatableMarkup("With theme: the theme's regions with id and label, for mcp_place_block."),
    ),
  ],
)]
class ListAvailableBlocks extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'blocks';

  protected const DRUPAL_PERMISSIONS = ['administer blocks', 'configure any layout'];


  /**
   * The block service.
   *
   * @var \Drupal\mcp_tools_blocks\Service\BlockService
   */
  protected BlockService $blockService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->blockService = $container->get('mcp_tools_blocks.block');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $query = trim((string) ($input['query'] ?? ''));
    $theme = trim((string) ($input['theme'] ?? ''));
    return $this->blockService->listAvailableBlocks($query !== '' ? $query : NULL, $theme !== '' ? $theme : NULL);
  }

}
