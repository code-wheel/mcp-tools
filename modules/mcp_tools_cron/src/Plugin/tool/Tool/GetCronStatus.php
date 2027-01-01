<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_cron\Plugin\tool\Tool;

use Drupal\mcp_tools_cron\Service\CronService;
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
  id: 'mcp_cron_get_status',
  label: new TranslatableMarkup('Get Cron Status'),
  description: new TranslatableMarkup('Get cron status including last run time, schedule, and registered jobs.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'last_run_timestamp' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Last run (Unix time)'),
      description: new TranslatableMarkup('When cron last ran, as a Unix time.'),
      required: FALSE,
    ),
    'autorun_threshold' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Runs every'),
      description: new TranslatableMarkup('How often cron runs by itself, in seconds; 0 when it does not.'),
      required: FALSE,
    ),
    'threshold_human' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Runs every (in words)'),
      description: new TranslatableMarkup('The same in words.'),
      required: FALSE,
    ),
    'jobs_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Jobs'),
      description: new TranslatableMarkup('Number of cron jobs.'),
      required: FALSE,
    ),
    'last_run' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Last cron run time'),
      description: new TranslatableMarkup('ISO 8601 timestamp of last successful cron run.'),
    ),
    'is_overdue' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Is cron overdue'),
      description: new TranslatableMarkup('True if cron has not run within threshold. Consider running mcp_cron_run.'),
    ),
    'jobs' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Registered cron jobs'),
      description: new TranslatableMarkup('Array of modules with cron implementations and their last run times.'),
    ),
  ],
)]
class GetCronStatus extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'cron';

  protected const DRUPAL_PERMISSIONS = ['administer site configuration'];


  /**
   * The cron service.
   *
   * @var \Drupal\mcp_tools_cron\Service\CronService
   */
  protected CronService $cronService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->cronService = $container->get('mcp_tools_cron.cron_service');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    // The service's answer as it is: wrapped in another "data", every
    // declared output was empty and the tool said success.
    return $this->cronService->getCronStatus();
  }

}
