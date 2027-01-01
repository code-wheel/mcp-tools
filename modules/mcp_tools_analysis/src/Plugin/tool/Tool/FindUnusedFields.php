<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_analysis\Plugin\tool\Tool;

use Drupal\mcp_tools_analysis\Service\AnalysisService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_analysis_unused_fields',
  label: new TranslatableMarkup('Find Unused Fields'),
  description: new TranslatableMarkup('Find fields with no data across all entities. Helps identify fields to clean up.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'not_checked' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Not checked'),
      description: new TranslatableMarkup('Fields that could not be checked, so may be used.'),
      required: FALSE,
    ),
    'unused_fields' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Unused Fields'),
      description: new TranslatableMarkup('List of fields with no data, including entity type, bundle, and field type'),
    ),
    'unused_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Unused Count'),
      description: new TranslatableMarkup('Number of unused fields found'),
    ),
    'suggestions' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Suggestions'),
      description: new TranslatableMarkup('Recommendations for handling unused fields.'),
    ),
  ],
)]
class FindUnusedFields extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'analysis';

  protected const DRUPAL_PERMISSIONS = ['administer content types', 'administer node fields'];


  /**
   * The analysis service.
   */
  protected AnalysisService $analysisService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->analysisService = $container->get('mcp_tools_analysis.analysis');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    return $this->analysisService->findUnusedFields();
  }

}
