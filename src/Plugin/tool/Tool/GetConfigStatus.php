<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Plugin\tool\Tool;

use Drupal\mcp_tools\Service\ConfigAnalysisService;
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
  id: 'mcp_tools_get_config_status',
  label: new TranslatableMarkup('Get Config Status'),
  description: new TranslatableMarkup('Check configuration synchronization status between active and sync storage.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'sync_directory_exists' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Sync directory'),
      description: new TranslatableMarkup('Whether the config sync directory exists; without it nothing can be compared.'),
      required: FALSE,
    ),
    'has_changes' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Has Pending Changes'),
      description: new TranslatableMarkup('True if there are differences between active and sync config storage.'),
    ),
    'total_changes' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total Changes'),
      description: new TranslatableMarkup('Number of config objects that differ.'),
    ),
    'changes' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Change Details'),
      description: new TranslatableMarkup('Array of changes with name, operation (create, update, delete, rename), and collection.'),
    ),
  ],
)]
class GetConfigStatus extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'config';

  protected const DRUPAL_PERMISSIONS = ['synchronize configuration'];


  /**
   * The config analysis.
   *
   * @var \Drupal\mcp_tools\Service\ConfigAnalysisService
   */
  protected ConfigAnalysisService $configAnalysis;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->configAnalysis = $container->get('mcp_tools.config_analysis');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $status = $this->configAnalysis->getConfigStatus();
    // A comparison that failed said "no changes", with success.
    if (isset($status['error'])) {
      return ['success' => FALSE, 'error' => $status['error']];
    }
    return [
      'success' => TRUE,
      'data' => $status,
    ];
  }

}
