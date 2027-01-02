<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_scheduler\Plugin\tool\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools_scheduler\Service\SchedulerService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\NodeInterface;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_scheduler_publish',
  label: new TranslatableMarkup('Schedule Publish'),
  description: new TranslatableMarkup('Schedule content for publication at a specific date/time.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity Type'),
      description: new TranslatableMarkup("The entity type (currently only 'node' is supported)"),
      required: FALSE,
      default_value: 'node',
    ),
    'entity_id' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Entity ID'),
      description: new TranslatableMarkup('The node ID to schedule'),
      required: TRUE,
    ),
    'timestamp' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Timestamp'),
      description: new TranslatableMarkup('Unix timestamp or date string (e.g., "2024-12-25 09:00:00") for scheduled publication'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node that was scheduled.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('Title of the scheduled content.'),
    ),
    'scheduled_publish' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Scheduled Date'),
      description: new TranslatableMarkup('Human-readable scheduled publication date.'),
    ),
    'timestamp' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Unix Timestamp'),
      description: new TranslatableMarkup('Unix timestamp of scheduled publication.'),
    ),
    'unpublished_now' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Unpublished now'),
      description: new TranslatableMarkup('TRUE where the content was published and went off the site with this call: Scheduler unpublishes content that has a date to be published on.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success or error details.'),
    ),
  ],
)]
class SchedulePublish extends McpToolsToolBase implements AsksFirstInterface {

  /**
   * Why this call needs a yes from a person, if it does.
   *
   * Scheduler unpublishes content that gets a date to be published on: a
   * page that is live goes off the site at once.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   *
   * @return string|null
   *   What happens to a live page, or NULL for content that is not out.
   */
  public function reasonToAsk(array $arguments): ?string {
    $id = $arguments['entity_id'] ?? NULL;
    if (($arguments['entity_type'] ?? 'node') !== 'node' || !is_numeric($id)) {
      return NULL;
    }
    try {
      $node = $this->entityTypeManager->getStorage('node')->load((int) $id);
    }
    catch (\Throwable) {
      return NULL;
    }
    if (!$node instanceof NodeInterface || !$node->access('update') || !$this->schedulerService->wouldUnpublishNow($node, self::time($arguments['timestamp'] ?? 0) ?? 0)) {
      return NULL;
    }
    return sprintf("'%s' (node %d) is published. Scheduler unpublishes content that has a date to be published on: this takes it off the site now, until that date.", $node->label(), $node->id());
  }

  protected const MCP_CATEGORY = 'scheduler';


  /**
   * The scheduler service.
   *
   * @var \Drupal\mcp_tools_scheduler\Service\SchedulerService
   */
  protected SchedulerService $schedulerService;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->schedulerService = $container->get('mcp_tools_scheduler.scheduler');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $entityType = $input['entity_type'] ?? 'node';
    $entityId = $input['entity_id'] ?? 0;
    $timestamp = $input['timestamp'] ?? 0;

    if (empty($entityId)) {
      return ['success' => FALSE, 'error' => 'Entity ID is required.'];
    }

    if (empty($timestamp)) {
      return ['success' => FALSE, 'error' => 'Timestamp is required.'];
    }

    // Support both integer timestamp and date string.
    $time = self::time($timestamp);
    if ($time === NULL) {
      return [
        'success' => FALSE,
        'error' => "Invalid timestamp format. Provide a Unix timestamp or parseable date string.",
      ];
    }

    return $this->schedulerService->schedulePublish($entityType, (int) $entityId, $time);
  }

  /**
   * The time a call gives, as a number or as a date in words.
   *
   * One reading for the question and for the call: the question read
   * "2027-06-01" as the number 2027, and nobody was asked.
   */
  private static function time(mixed $given): ?int {
    if (is_numeric($given)) {
      return (int) $given;
    }
    $time = is_string($given) ? strtotime($given) : FALSE;
    return $time === FALSE ? NULL : $time;
  }

}
