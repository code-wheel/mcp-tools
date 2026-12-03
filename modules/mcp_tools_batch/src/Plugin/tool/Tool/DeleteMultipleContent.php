<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_batch\Plugin\tool\Tool;

use Drupal\mcp_tools_batch\Service\BatchService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_batch_delete_content',
  label: new TranslatableMarkup('Batch Delete Content'),
  description: new TranslatableMarkup('Delete multiple content items (nodes) at once. Maximum 50 items per operation.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'ids' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Node IDs'),
      description: new TranslatableMarkup('Array of node IDs to delete.'),
      required: TRUE,
    ),
    'force' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Force Delete'),
      description: new TranslatableMarkup('If true, delete even published content. Default is false (only unpublished content will be deleted).'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'total_requested' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total Requested'),
      description: new TranslatableMarkup('Number of items requested for deletion.'),
    ),
    'deleted_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Deleted Count'),
      description: new TranslatableMarkup('Number of items permanently deleted.'),
    ),
    'skipped_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Skipped Count'),
      description: new TranslatableMarkup('Number of published items skipped (use force=true to delete these).'),
    ),
    'error_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Error Count'),
      description: new TranslatableMarkup('Number of items that failed to delete.'),
    ),
    'deleted' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Deleted Items'),
      description: new TranslatableMarkup('Array of deleted items with nid, title, type and used_by_count: how many reference fields of other content pointed at it (links in text are not looked for in a batch).'),
    ),
    'skipped' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Skipped Items'),
      description: new TranslatableMarkup('Array of skipped published items. Use force=true to include.'),
    ),
    'errors' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Errors'),
      description: new TranslatableMarkup('Array of errors with nid and error message for each failure.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Summary of the batch delete operation.'),
    ),
  ],
)]
class DeleteMultipleContent extends McpToolsToolBase implements AsksFirstInterface {

  /**
   * {@inheritdoc}
   *
   * How many of the pages other content points at, for the person who is
   * asked. Of the pages this user may delete only.
   */
  public function reasonToAsk(array $arguments): ?string {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($arguments['ids'] ?? [])))));
    if ($ids === [] || count($ids) > BatchService::BATCH_LIMIT) {
      return NULL;
    }
    // The pages this call would delete: those that are there, that this
    // user may delete, and without force only the unpublished ones.
    $force = !empty($arguments['force']);
    $mine = [];
    foreach (\Drupal::entityTypeManager()->getStorage('node')->loadMultiple($ids) as $node) {
      if (EntityAccess::denied($node, 'delete') === NULL && ($force || !$node->isPublished())) {
        $mine[$node->id()] = (string) $node->label();
      }
    }
    $counts = array_intersect_key(\Drupal::service('mcp_tools.where_used')->countsOf('node', array_keys($mine)), $mine);
    if ($counts === []) {
      return NULL;
    }
    arsort($counts);
    $named = [];
    foreach (array_slice($counts, 0, 5, TRUE) as $nid => $count) {
      $named[] = sprintf("'%s' (node %s, %d times)", mb_substr((string) preg_replace('/\s+/u', ' ', $mine[$nid]), 0, 80), $nid, $count);
    }
    return sprintf('This deletes %d pages. Other content points at %d of these %d and would show nothing in their place: %s%s. Only reference fields were asked, not links in text.', count($mine), count($counts), count($mine), implode(', ', $named), count($counts) > 5 ? ', and ' . (count($counts) - 5) . ' more' : '');
  }

  protected const MCP_CATEGORY = 'batch';


  /**
   * The batch service.
   *
   * @var \Drupal\mcp_tools_batch\Service\BatchService
   */
  protected BatchService $batchService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->batchService = $container->get('mcp_tools_batch.batch');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $ids = $input['ids'] ?? [];
    $force = (bool) ($input['force'] ?? FALSE);

    if (empty($ids)) {
      return ['success' => FALSE, 'error' => 'Node IDs array is required.'];
    }

    return $this->batchService->deleteMultipleContent($ids, $force);
  }

}
