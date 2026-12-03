<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_queue_test\Plugin\QueueWorker;

use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Does every item but the one that says "poison", and notes which it did.
 */
#[QueueWorker(
  id: 'mcp_tools_queue_test_poison',
  title: new TranslatableMarkup('MCP Tools queue test'),
  cron: ['time' => 5],
)]
final class PoisonWorker extends QueueWorkerBase {

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $state = \Drupal::state();
    $tried = $state->get('mcp_tools_queue_test.tried', []);
    $tried[] = $data;
    $state->set('mcp_tools_queue_test.tried', $tried);
    if ($data === 'poison') {
      throw new \RuntimeException('This item cannot be done.');
    }
  }

}
