<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ultimate_cron\Plugin\tool\Tool;

use Drupal\mcp_tools_ultimate_cron\Service\UltimateCronService;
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
  id: 'mcp_ultimate_cron_list_jobs',
  label: new TranslatableMarkup('List Ultimate Cron Jobs'),
  description: new TranslatableMarkup('List all Ultimate Cron jobs with their status.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'jobs' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('List of Ultimate Cron jobs'),
      description: new TranslatableMarkup('Array of job objects with id, title, module, status, and last_run. Use id with mcp_ultimate_cron_get_job for full details.'),
    ),
    'count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total number of jobs'),
      description: new TranslatableMarkup('Total count of Ultimate Cron jobs registered in the system.'),
    ),
  ],
)]
class ListJobs extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'ultimate_cron';

  protected const DRUPAL_PERMISSIONS = ['administer ultimate cron', 'view cron jobs'];


  /**
   * The Ultimate Cron service.
   *
   * @var \Drupal\mcp_tools_ultimate_cron\Service\UltimateCronService
   */
  protected UltimateCronService $ultimateCronService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->ultimateCronService = $container->get('mcp_tools_ultimate_cron.ultimate_cron_service');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    return $this->ultimateCronService->listJobs();
  }

}
