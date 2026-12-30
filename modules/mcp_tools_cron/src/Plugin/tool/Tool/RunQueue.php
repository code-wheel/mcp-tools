<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_cron\Plugin\tool\Tool;

use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools_cron\Service\CronService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_cron_run_queue',
  label: new TranslatableMarkup('Run Queue'),
  description: new TranslatableMarkup('Process items from a specific queue.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'queue' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Queue Name'),
      description: new TranslatableMarkup('The queue to process.'),
      required: TRUE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Maximum items to process (default: 100).'),
      required: FALSE,
      default_value: 100,
    ),
  ],
  output_definitions: [
    'success' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Success status'),
      description: new TranslatableMarkup('True if queue processing completed without errors.'),
    ),
    'processed' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Items processed'),
      description: new TranslatableMarkup('Number of queue items processed in this run.'),
    ),
    'failed' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Failed'),
      description: new TranslatableMarkup('Items whose worker failed; they are put back in the queue.'),
    ),
    'suspended' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Suspended'),
      description: new TranslatableMarkup('Whether the worker stopped the queue for now (its service is down, for example).'),
    ),
    'remaining' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Items remaining'),
      description: new TranslatableMarkup('Items still in queue. Run again if > 0.'),
    ),
  ],
)]
class RunQueue extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'cron';


  /**
   * The cron service.
   *
   * @var \Drupal\mcp_tools_cron\Service\CronService
   */
  protected CronService $cronService;
  /**
   * The access manager.
   *
   * @var \Drupal\mcp_tools\Service\AccessManager
   */
  protected AccessManager $accessManager;
  /**
   * The audit logger.
   *
   * @var \Drupal\mcp_tools\Service\AuditLogger
   */
  protected AuditLogger $auditLogger;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->cronService = $container->get('mcp_tools_cron.cron_service');
    $instance->accessManager = $container->get('mcp_tools.access_manager');
    $instance->auditLogger = $container->get('mcp_tools.audit_logger');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    // Check write access.
    $accessCheck = $this->accessManager->checkWriteAccess('run', 'queue');
    if (!$accessCheck['allowed']) {
      return [
        'success' => FALSE,
        'error' => $accessCheck['reason'],
        'code' => $accessCheck['code'] ?? 'ACCESS_DENIED',
      ];
    }

    $queueName = $input['queue'] ?? '';
    $limit = $input['limit'] ?? 100;

    if (empty($queueName)) {
      return [
        'success' => FALSE,
        'error' => 'queue is required.',
      ];
    }

    $result = $this->cronService->runQueue($queueName, (int) $limit);

    if ($result['success']) {
      $this->auditLogger->log('run', 'queue', $queueName, [
        'processed' => $result['processed'] ?? 0,
        'failed' => $result['failed'] ?? 0,
      ]);
    }

    return $result;
  }

}
