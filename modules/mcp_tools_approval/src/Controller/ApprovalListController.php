<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_approval\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Url;
use Drupal\mcp_tools_approval\Service\ApprovalQueue;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The calls that wait for a person, and the newest decisions.
 */
class ApprovalListController extends ControllerBase {

  public function __construct(
    protected ApprovalQueue $queue,
    protected DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('mcp_tools_approval.gate'), $container->get('date.formatter'));
  }

  /**
   * The page.
   */
  public function list(): array {
    $rows = [];
    foreach ($this->queue->pending() as $id => $row) {
      $tool = '<strong>' . htmlspecialchars((string) $row['plugin_id']) . '</strong><br>' . htmlspecialchars((string) $row['reason']);
      $rows[] = [
        '#' . $id,
        ['data' => ['#markup' => $tool]],
        ['data' => ['#type' => 'html_tag', '#tag' => 'pre', '#value' => htmlspecialchars((string) $row['arguments'])]],
        $this->queue->name((int) $row['requester_uid']) . ' (' . $row['client'] . ')',
        $this->dateFormatter->format((int) $row['created'], 'short'),
        [
          'data' => [
            '#type' => 'operations',
            '#links' => [
              'approve' => [
                'title' => $this->t('Approve'),
                'url' => Url::fromRoute('mcp_tools_approval.decide', ['request' => $id, 'op' => 'approve']),
              ],
              'deny' => [
                'title' => $this->t('Deny'),
                'url' => Url::fromRoute('mcp_tools_approval.decide', ['request' => $id, 'op' => 'deny']),
              ],
            ],
          ],
        ],
      ];
    }
    $decided = [];
    foreach ($this->queue->decided() as $id => $row) {
      $decided[] = [
        '#' . $id,
        (string) $row['plugin_id'],
        (string) $row['status'],
        $this->queue->name((int) $row['decided_by']),
        $row['decided'] ? $this->dateFormatter->format((int) $row['decided'], 'short') : '',
        $this->queue->name((int) $row['requester_uid']) . ' (' . $row['client'] . ')',
      ];
    }
    $intro = $this->t('Strong calls that nobody could confirm (the client cannot ask its user, or the caller is not a person) wait here. An approved call runs once, when its client makes the same call again, with every other check as usual. An approval or a denial stands for @hours hours; a request waits @days days.', [
      '@hours' => ApprovalQueue::DECIDED_HOURS,
      '@days' => ApprovalQueue::PENDING_DAYS,
    ]);
    return [
      'intro' => ['#markup' => '<p>' . $intro . '</p>'],
      'pending' => [
        '#type' => 'table',
        '#caption' => $this->t('Waiting'),
        '#header' => [
          $this->t('Request'),
          $this->t('Tool and why'),
          $this->t('Arguments'),
          $this->t('Asked by'),
          $this->t('Asked'),
          $this->t('Decide'),
        ],
        '#rows' => $rows,
        '#empty' => $this->t('No call waits for approval.'),
      ],
      'decided' => [
        '#type' => 'table',
        '#caption' => $this->t('Decided'),
        '#header' => [
          $this->t('Request'),
          $this->t('Tool'),
          $this->t('Status'),
          $this->t('Decided by'),
          $this->t('Decided'),
          $this->t('Asked by'),
        ],
        '#rows' => $decided,
        '#empty' => $this->t('No decisions yet.'),
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

}
