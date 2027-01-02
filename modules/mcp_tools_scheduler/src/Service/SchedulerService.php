<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_scheduler\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\node\NodeInterface;

/**
 * Service for scheduling content publish/unpublish operations.
 *
 * Integrates with the Scheduler contrib module which adds publish_on
 * and unpublish_on fields to nodes.
 */
class SchedulerService {

  /**
   * How many scheduled items are looked through for one's own, per kind.
   *
   * As many as one call can list, so that it loads no more than that.
   */
  protected const SCANNED = 500;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected TimeInterface $time,
    protected ?ConfigFactoryInterface $configFactory = NULL,
    protected ?object $moderationInformation = NULL,
    protected ?AccountInterface $currentUser = NULL,
  ) {}

  /**
   * Why a date cannot be set on this node, or NULL.
   *
   * On moderated content the workflow's state decides the status, and
   * Content Moderation puts it back on every save: Scheduler's date does
   * nothing by itself there (a site needs Scheduler Content Moderation
   * Integration, and its own fields, for that). And the save of what is
   * live made a new live revision over a draft that waits.
   */
  private function moderated(object $node): ?string {
    if ($this->moderationInformation === NULL || !$this->moderationInformation->isModeratedEntity($node)) {
      return NULL;
    }
    return sprintf("Content %d is under a moderation workflow: its state decides whether it is published, so a date from Scheduler alone does nothing there. Nothing was saved. To publish or unpublish it, use mcp_moderation_set_state when the time has come; a site that wants dates for moderated content needs the module Scheduler Content Moderation Integration, set up by a person.", $node->id());
  }

  /**
   * Whether Scheduler acts on this node's content type.
   *
   * Scheduler adds publish_on and unpublish_on to every node, so having the
   * field says nothing. It only publishes or unpublishes content types that
   * have the feature switched on, and ignores a date set on any other.
   *
   * @param object $node
   *   The node.
   * @param string $process
   *   Either "publish" or "unpublish".
   */
  protected function schedulingEnabled(object $node, string $process): bool {
    if (!$node->hasField($process . '_on')) {
      return FALSE;
    }
    $default = (bool) $this->configFactory?->get('scheduler.settings')->get('default_' . $process . '_enable');
    $type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    return $type instanceof ThirdPartySettingsInterface
      ? (bool) $type->getThirdPartySetting('scheduler', $process . '_enable', $default)
      : $default;
  }

  /**
   * Get scheduled content.
   *
   * @param string $type
   *   Filter by schedule type: 'publish', 'unpublish', or 'all'.
   * @param int $limit
   *   Maximum number of items to return.
   * @param int $offset
   *   Number of items to skip (for pagination).
   *
   * @return array
   *   Result array with scheduled content.
   */
  public function getScheduledContent(string $type = 'all', int $limit = 50, int $offset = 0): array {
    $results = [];
    // Scheduler's own list of what waits is for "view scheduled content",
    // drafts and all: a holder sees the same here. One who schedules sees
    // the dates of what they may see and write, and no one else any.
    if (($denied = EntityAccess::permissionDenied(['view scheduled content', 'schedule publishing of nodes'], 'list scheduled content')) !== NULL) {
      return $denied;
    }
    $schedulerList = EntityAccess::permissionDenied('view scheduled content', 'list scheduled content') === NULL;

    try {
      // One more than asked for, of each kind, tells whether there are more.
      $want = $limit + $offset + 1;
      $cut = FALSE;
      foreach ($type === 'all' ? ['publish', 'unpublish'] : [$type] as $kind) {
        $field = $kind . '_on';
        [$nodes, $stopped] = $this->waiting($field, $want, $schedulerList);
        $cut = $cut || $stopped;
        foreach ($nodes as $node) {
          $results[] = [
            'nid' => (int) $node->id(),
            'title' => $node->getTitle(),
            'type' => $node->bundle(),
            'schedule_type' => $kind,
            'scheduled_date' => date('Y-m-d H:i:s', (int) $node->get($field)->value),
            'timestamp' => (int) $node->get($field)->value,
            'status' => $node->isPublished() ? 'published' : 'unpublished',
          ];
        }
      }
      if ($cut && count($results) <= $offset) {
        return [
          'success' => FALSE,
          'error' => sprintf('More than %d items are scheduled, and among those this user has no more. Ask for one item with mcp_scheduler_get_schedule, or connect as a user with "view scheduled content".', static::SCANNED),
          'code' => 'TOO_MANY',
        ];
      }

      // Sort combined results by timestamp.
      usort($results, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);

      // Calculate total before applying pagination.
      $totalBeforePagination = count($results);

      // Apply offset and limit after combining and sorting.
      $results = array_slice($results, $offset, $limit);

      return [
        'success' => TRUE,
        'data' => [
          'items' => $results,
          'count' => count($results),
          'filter' => $type,
          'pagination' => [
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => $cut || $totalBeforePagination > ($offset + $limit),
          ],
        ],
      ];
    }
    catch (\Exception $e) {
      return ['success' => FALSE, 'error' => 'Failed to retrieve scheduled content: ' . $e->getMessage()];
    }
  }

  /**
   * The first nodes that wait, earliest first, of those the user may see.
   *
   * Who schedules sees their own dates among everyone's, which a query
   * cannot tell apart: it is asked on until there are enough. Others' pages
   * filled a short list, and it was empty when they were taken out.
   *
   * @param string $field
   *   The field: publish_on or unpublish_on.
   * @param int $want
   *   How many.
   * @param bool $schedulerList
   *   Whether the user sees everything that waits, as in Scheduler's list.
   *
   * @return array{0: object[], 1: bool}
   *   The nodes, and whether it stopped before the last one.
   */
  private function waiting(string $field, int $want, bool $schedulerList): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = static function (int $start, int $length) use ($storage, $field, $schedulerList): array {
      $query = $storage->getQuery()
        ->accessCheck(TRUE)
        ->condition($field, 0, '>')
        ->sort($field, 'ASC')
        ->sort('nid', 'ASC')
        ->range($start, $length);
      // What waits is mostly unpublished: only what the user may see.
      if (!$schedulerList) {
        EntityAccess::onlyVisibleNodes($query);
      }
      return $query->execute();
    };
    $page = $schedulerList ? $want : min(max($want, 50), static::SCANNED);
    $found = [];
    for ($start = 0; $start < static::SCANNED; $start += $page) {
      $nids = $ids($start, $page);
      foreach ($nids ? $storage->loadMultiple($nids) : [] as $node) {
        if ($schedulerList || $this->dateVisible($node, $field)) {
          $found[] = $node;
        }
      }
      if (count($found) >= $want || count($nids) < $page) {
        return [array_slice($found, 0, $want), FALSE];
      }
    }
    return [$found, $ids($start, 1) !== []];
  }

  /**
   * Whether the user may see this node and its date on the site.
   *
   * @param object $node
   *   The node.
   * @param string $field
   *   The field: publish_on or unpublish_on.
   */
  protected function dateVisible(object $node, string $field): bool {
    if (EntityAccess::denied($node, 'view') !== NULL || $this->datesDenied($node) !== NULL) {
      return FALSE;
    }
    return !EntityAccess::applies() || !$node->hasField($field) || $node->get($field)->access('view');
  }

  /**
   * The refusal when the user may not see this node's dates, or NULL.
   *
   * As Scheduler shows them: to "view scheduled content" in its lists, and
   * to one who schedules on their own tab and on the form of what they
   * edit.
   */
  protected function datesDenied(object $node): ?array {
    $denied = EntityAccess::permissionDenied('view scheduled content', 'see when content is scheduled');
    if ($denied === NULL) {
      return NULL;
    }
    $user = $this->currentUser;
    if ($user !== NULL && $user->hasPermission('schedule publishing of nodes')
      && (($user->isAuthenticated() && (int) $node->getOwnerId() === (int) $user->id()) || EntityAccess::denied($node, 'update') === NULL)) {
      return NULL;
    }
    return $denied;
  }

  /**
   * The refusal when the user may not set these date fields, or NULL.
   *
   * @param object $node
   *   The node.
   * @param string[] $fields
   *   The fields: publish_on, unpublish_on or both.
   */
  protected function dateFieldsDenied(object $node, array $fields): ?array {
    $fields = array_values(array_filter($fields, static fn(string $field): bool => $node->hasField($field)));
    return $fields === [] ? NULL : EntityAccess::fieldsDenied($node, $fields);
  }

  /**
   * Whether a date to be published on takes this node off the site now.
   *
   * For the question before the call: only where the call would go on, so
   * that a call that is refused anyway says why itself.
   */
  public function wouldUnpublishNow(object $node, int $timestamp): bool {
    if (!$node instanceof NodeInterface || !$node->isPublished() || $this->moderated($node) !== NULL || !$this->schedulingEnabled($node, 'publish')) {
      return FALSE;
    }
    $unpublishOn = (int) $node->get('unpublish_on')->value;
    return $timestamp > $this->time->getCurrentTime() && !($unpublishOn > 0 && $unpublishOn <= $timestamp);
  }

  /**
   * Schedule content for publication.
   *
   * @param string $entityType
   *   The entity type (currently only 'node' is supported).
   * @param int $entityId
   *   The entity ID.
   * @param int $timestamp
   *   Unix timestamp for scheduled publication.
   *
   * @return array
   *   Result array.
   */
  public function schedulePublish(string $entityType, int $entityId, int $timestamp): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if ($entityType !== 'node') {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not supported. Only 'node' is currently supported.",
      ];
    }

    $node = $this->entityTypeManager->getStorage('node')->load($entityId);
    if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
      return $denied;
    }
    if (!$node) {
      return [
        'success' => FALSE,
        'error' => "Node with ID $entityId not found.",
      ];
    }
    if (($why = $this->moderated($node)) !== NULL) {
      return ['success' => FALSE, 'error' => $why, 'code' => 'MODERATED'];
    }

    if (!$this->schedulingEnabled($node, 'publish')) {
      return [
        'success' => FALSE,
        'error' => "Content type '{$node->bundle()}' is not configured for scheduling. Enable scheduling for this content type in the Scheduler settings.",
      ];
    }
    // The date field is Scheduler's, which keeps it for "schedule
    // publishing of nodes" (audit of 1.0.0-beta43). After the answer for a
    // type without scheduling, which Scheduler's access refuses too.
    if (($denied = $this->dateFieldsDenied($node, ['publish_on'])) !== NULL) {
      return $denied;
    }

    $currentTime = $this->time->getCurrentTime();
    if ($timestamp <= $currentTime) {
      return ['success' => FALSE, 'error' => 'Scheduled time must be in the future.'];
    }

    $unpublishOn = (int) $node->get('unpublish_on')->value;
    if ($unpublishOn > 0 && $unpublishOn <= $timestamp) {
      return [
        'success' => FALSE,
        'error' => sprintf("Content '%s' is to be unpublished on %s, which is not after this date. Scheduler takes a date to publish on only before the date to unpublish on: change or cancel that one first.", $node->getTitle(), date('Y-m-d H:i:s', $unpublishOn)),
        'code' => 'VALIDATION_ERROR',
      ];
    }

    try {
      // Scheduler unpublishes content that has a date to be published on,
      // at this save: a page that is live goes off the site until then.
      $wasPublished = $node->isPublished();
      $node->set('publish_on', $timestamp);
      $node->save();
      $unpublishedNow = $wasPublished && !$node->isPublished();

      $this->auditLogger->logSuccess('schedule_publish', 'node', (string) $entityId, [
        'title' => $node->getTitle(),
        'scheduled_date' => date('Y-m-d H:i:s', (int) $timestamp),
        'unpublished_now' => $unpublishedNow,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $entityId,
          'title' => $node->getTitle(),
          'scheduled_publish' => date('Y-m-d H:i:s', (int) $timestamp),
          'timestamp' => $timestamp,
          'unpublished_now' => $unpublishedNow,
          'message' => "Content '{$node->getTitle()}' scheduled for publication on "
            . date('Y-m-d H:i:s', (int) $timestamp) . "."
            . ($unpublishedNow ? ' It was published and is unpublished now: Scheduler keeps content off the site until its date.' : ''),
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('schedule_publish', 'node', (string) $entityId, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to schedule publication: ' . $e->getMessage()];
    }
  }

  /**
   * Schedule content for unpublication.
   *
   * @param string $entityType
   *   The entity type (currently only 'node' is supported).
   * @param int $entityId
   *   The entity ID.
   * @param int $timestamp
   *   Unix timestamp for scheduled unpublication.
   *
   * @return array
   *   Result array.
   */
  public function scheduleUnpublish(string $entityType, int $entityId, int $timestamp): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if ($entityType !== 'node') {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not supported. Only 'node' is currently supported.",
      ];
    }

    $node = $this->entityTypeManager->getStorage('node')->load($entityId);
    if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
      return $denied;
    }
    if (!$node) {
      return [
        'success' => FALSE,
        'error' => "Node with ID $entityId not found.",
      ];
    }
    if (($why = $this->moderated($node)) !== NULL) {
      return ['success' => FALSE, 'error' => $why, 'code' => 'MODERATED'];
    }

    if (!$this->schedulingEnabled($node, 'unpublish')) {
      return [
        'success' => FALSE,
        'error' => "Content type '{$node->bundle()}' is not configured for scheduling. Enable scheduling for this content type in the Scheduler settings.",
      ];
    }
    // The date field is Scheduler's, which keeps it for "schedule
    // publishing of nodes" (audit of 1.0.0-beta43). After the answer for a
    // type without scheduling, which Scheduler's access refuses too.
    if (($denied = $this->dateFieldsDenied($node, ['unpublish_on'])) !== NULL) {
      return $denied;
    }

    $currentTime = $this->time->getCurrentTime();
    if ($timestamp <= $currentTime) {
      return ['success' => FALSE, 'error' => 'Scheduled time must be in the future.'];
    }

    $publishOn = (int) $node->get('publish_on')->value;
    if ($publishOn > 0 && $timestamp <= $publishOn) {
      return [
        'success' => FALSE,
        'error' => sprintf("Content '%s' is to be published on %s, which is not before this date. Scheduler takes a date to unpublish on only after the date to publish on.", $node->getTitle(), date('Y-m-d H:i:s', $publishOn)),
        'code' => 'VALIDATION_ERROR',
      ];
    }

    try {
      $node->set('unpublish_on', $timestamp);
      $node->save();

      $this->auditLogger->logSuccess('schedule_unpublish', 'node', (string) $entityId, [
        'title' => $node->getTitle(),
        'scheduled_date' => date('Y-m-d H:i:s', (int) $timestamp),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $entityId,
          'title' => $node->getTitle(),
          'scheduled_unpublish' => date('Y-m-d H:i:s', (int) $timestamp),
          'timestamp' => $timestamp,
          'message' => "Content '{$node->getTitle()}' scheduled for unpublication on "
            . date('Y-m-d H:i:s', (int) $timestamp) . ".",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('schedule_unpublish', 'node', (string) $entityId, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to schedule unpublication: ' . $e->getMessage()];
    }
  }

  /**
   * Cancel scheduled publish/unpublish.
   *
   * @param string $entityType
   *   The entity type (currently only 'node' is supported).
   * @param int $entityId
   *   The entity ID.
   * @param string $type
   *   Which schedule to cancel: 'publish', 'unpublish', or 'all'.
   *
   * @return array
   *   Result array.
   */
  public function cancelSchedule(string $entityType, int $entityId, string $type = 'all'): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if ($entityType !== 'node') {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not supported. Only 'node' is currently supported.",
      ];
    }

    $node = $this->entityTypeManager->getStorage('node')->load($entityId);
    if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
      return $denied;
    }
    // The date fields are Scheduler's, which keeps them for "schedule
    // publishing of nodes" (audit of 1.0.0-beta43).
    // Of the dates there are to clear: Scheduler's access refuses a date
    // of a kind the type does not schedule, to everyone, so "all" on a
    // type that only publishes was refused (review of the audit fixes).
    $clearing = array_values(array_filter($type === 'all' ? ['publish_on', 'unpublish_on'] : [$type . '_on'], static fn(string $field): bool => $node !== NULL && $node->hasField($field) && !$node->get($field)->isEmpty()));
    if ($node && ($denied = $this->dateFieldsDenied($node, $clearing)) !== NULL) {
      return $denied;
    }
    if (!$node) {
      return [
        'success' => FALSE,
        'error' => "Node with ID $entityId not found.",
      ];
    }
    if (($why = $this->moderated($node)) !== NULL) {
      return ['success' => FALSE, 'error' => $why, 'code' => 'MODERATED'];
    }

    try {
      $cancelled = [];

      if (($type === 'publish' || $type === 'all') && $node->hasField('publish_on')) {
        $previousValue = $node->get('publish_on')->value;
        if ($previousValue) {
          $node->set('publish_on', NULL);
          $cancelled[] = 'publish';
        }
      }

      if (($type === 'unpublish' || $type === 'all') && $node->hasField('unpublish_on')) {
        $previousValue = $node->get('unpublish_on')->value;
        if ($previousValue) {
          $node->set('unpublish_on', NULL);
          $cancelled[] = 'unpublish';
        }
      }

      if (empty($cancelled)) {
        return [
          'success' => TRUE,
          'data' => [
            'nid' => $entityId,
            'title' => $node->getTitle(),
            'cancelled' => [],
            'message' => 'No scheduled actions found to cancel.',
          ],
        ];
      }

      $node->save();

      $this->auditLogger->logSuccess('cancel_schedule', 'node', (string) $entityId, [
        'title' => $node->getTitle(),
        'cancelled' => $cancelled,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $entityId,
          'title' => $node->getTitle(),
          'cancelled' => $cancelled,
          'message' => "Cancelled " . implode(' and ', $cancelled) . " schedule for '{$node->getTitle()}'.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('cancel_schedule', 'node', (string) $entityId, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to cancel schedule: ' . $e->getMessage()];
    }
  }

  /**
   * Get schedule info for specific content.
   *
   * @param string $entityType
   *   The entity type (currently only 'node' is supported).
   * @param int $entityId
   *   The entity ID.
   *
   * @return array
   *   Result array with schedule information.
   */
  public function getSchedule(string $entityType, int $entityId): array {
    if ($entityType !== 'node') {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not supported. Only 'node' is currently supported.",
      ];
    }

    $node = $this->entityTypeManager->getStorage('node')->load($entityId);
    if ($node && ($denied = EntityAccess::denied($node, 'view')) !== NULL) {
      return $denied;
    }
    if (!$node) {
      return [
        'success' => FALSE,
        'error' => "Node with ID $entityId not found.",
      ];
    }
    if (($denied = $this->datesDenied($node)) !== NULL) {
      return $denied;
    }

    try {
      $publishOn = NULL;
      $unpublishOn = NULL;

      if ($node->hasField('publish_on') && $node->get('publish_on')->value) {
        $timestamp = (int) $node->get('publish_on')->value;
        $publishOn = [
          'date' => date('Y-m-d H:i:s', (int) $timestamp),
          'timestamp' => $timestamp,
        ];
      }

      if ($node->hasField('unpublish_on') && $node->get('unpublish_on')->value) {
        $timestamp = (int) $node->get('unpublish_on')->value;
        $unpublishOn = [
          'date' => date('Y-m-d H:i:s', (int) $timestamp),
          'timestamp' => $timestamp,
        ];
      }

      $schedulingEnabled = $this->schedulingEnabled($node, 'publish') || $this->schedulingEnabled($node, 'unpublish');

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $entityId,
          'title' => $node->getTitle(),
          'type' => $node->bundle(),
          'status' => $node->isPublished() ? 'published' : 'unpublished',
          'scheduling_enabled' => $schedulingEnabled,
          'publish_on' => $publishOn,
          'unpublish_on' => $unpublishOn,
          'has_schedule' => $publishOn !== NULL || $unpublishOn !== NULL,
        ],
      ];
    }
    catch (\Exception $e) {
      return ['success' => FALSE, 'error' => 'Failed to get schedule: ' . $e->getMessage()];
    }
  }

}
