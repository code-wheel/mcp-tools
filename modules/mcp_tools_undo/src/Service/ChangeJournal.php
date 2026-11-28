<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_undo\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools_undo\Entity\McpToolCall;

/**
 * What each tool call changed, so that it can be undone.
 *
 * Content entities made, changed and deleted, and config saved and deleted,
 * while a tool call runs, kept on one mcp_tool_call entity a call. Each
 * change keeps what the undo needs (the revision before, or the values or
 * data before) and what it was after, so that a change made since can be
 * seen. Calls older than the keep_days setting are removed on cron.
 */
class ChangeJournal {

  /**
   * The entity of the running call, by call id: one load a request.
   *
   * @var array<string, int>
   */
  protected array $entityIds = [];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected McpToolCallContext $toolCallContext,
    protected AccountInterface $currentUser,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * A content entity the call made.
   */
  public function entityMade(ContentEntityInterface $entity): void {
    $this->add([
      'kind' => 'entity',
      'op' => 'made',
      'entity_type' => $entity->getEntityTypeId(),
      'id' => (string) $entity->id(),
      'label' => (string) $entity->label(),
      'after' => self::stamp($entity),
    ]);
  }

  /**
   * The revision that was live before this save made a new one live.
   *
   * @return string|null
   *   Its ID, or NULL when there was none before.
   */
  private function liveBefore(ContentEntityInterface $entity): ?string {
    $type = $entity->getEntityType();
    $default = $type->getRevisionMetadataKey('revision_default');
    $revision = $type->getKey('revision');
    if (!$default || !$revision) {
      return NULL;
    }
    $found = $this->entityTypeManager->getStorage($type->id())->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition($type->getKey('id'), $entity->id())
      ->condition($default, 1)
      ->condition($revision, $entity->getRevisionId(), '<')
      ->sort($revision, 'DESC')
      ->range(0, 1)
      ->execute();
    return $found === [] ? NULL : (string) array_key_first($found);
  }

  /**
   * A content entity the call changed.
   */
  public function entityChanged(ContentEntityInterface $entity): void {
    // getOriginal() came with Drupal 11.2; before, the "original" property.
    $original = method_exists($entity, 'getOriginal') ? $entity->getOriginal() : ($entity->original ?? NULL);
    if (!$original instanceof ContentEntityInterface) {
      return;
    }
    $revisionable = $entity instanceof RevisionableInterface && $entity->getEntityType()->isRevisionable();
    $change = [
      'kind' => 'entity',
      'op' => 'changed',
      'entity_type' => $entity->getEntityTypeId(),
      'id' => (string) $entity->id(),
      'label' => (string) $original->label(),
      'after' => self::stamp($entity),
    ];
    // The language the save was made in: each has its own versions.
    $change['langcode'] = $entity->language()->getId();
    // The revision the change was made on. For a draft that waits that is
    // the draft, not what is live ("the original"): with the live one as
    // "before", an undo put a new live revision over the whole draft.
    $loaded = $revisionable ? (string) $entity->getLoadedRevisionId() : '';
    if ($loaded !== '' && $loaded !== (string) $entity->getRevisionId()) {
      $change['revision_before'] = $loaded;
      // Made from a draft that waited, and live now: what was live before
      // has to come back too, or the undo leaves the published draft live.
      // Asked of the storage: Drupal 11 gives the draft as "the original"
      // of such a save, Drupal 10 what was live.
      if ($entity instanceof RevisionableInterface && $entity->isDefaultRevision()) {
        $live = $this->liveBefore($entity);
        if ($live !== NULL && $live !== $loaded) {
          $change['live_before'] = $live;
        }
      }
    }
    elseif ($revisionable && (string) $original->getRevisionId() !== (string) $entity->getRevisionId()) {
      $change['revision_before'] = (string) $original->getRevisionId();
    }
    else {
      // A save without a new revision changed the revision in place: only
      // the values before can put it back. toArray() is one language, the
      // source one: the others the save changed, added or took away are
      // kept beside it (a French change was "undone" with nothing put
      // back).
      $source = $original->getUntranslated();
      $change['values_before'] = $source->toArray();
      $own = $source->language()->getId();
      $now = $entity->getTranslationLanguages();
      foreach (array_keys($original->getTranslationLanguages()) as $langcode) {
        if ($langcode === $own) {
          continue;
        }
        $before = [];
        foreach ($original->getTranslation($langcode)->getTranslatableFields() as $name => $items) {
          $before[$name] = $items->getValue();
        }
        if (!isset($now[$langcode])) {
          $change['translations_before'][$langcode] = $before;
          continue;
        }
        $after = [];
        foreach ($entity->getTranslation($langcode)->getTranslatableFields() as $name => $items) {
          $after[$name] = $items->getValue();
        }
        if ($before != $after) {
          $change['translations_before'][$langcode] = $before;
        }
      }
      $change['translations_added'] = array_values(array_diff(array_keys($now), array_keys($original->getTranslationLanguages())));
    }
    $this->add($change);
  }

  /**
   * A content entity the call deleted.
   */
  public function entityDeleted(ContentEntityInterface $entity): void {
    $this->add([
      'kind' => 'entity',
      'op' => 'deleted',
      'entity_type' => $entity->getEntityTypeId(),
      'id' => (string) $entity->id(),
      'label' => (string) $entity->label(),
      'values_before' => $entity->getUntranslated()->toArray(),
      // toArray() is one language: the others came back missing.
      'translations_before' => self::otherLanguages($entity),
    ]);
  }

  /**
   * The translatable values of every language but the entity's own.
   *
   * @return array<string, array>
   *   Field values by language code.
   */
  private static function otherLanguages(ContentEntityInterface $entity): array {
    $entity = $entity->getUntranslated();
    $own = $entity->language()->getId();
    $others = [];
    foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
      if ($langcode === $own) {
        continue;
      }
      $translation = $entity->getTranslation($langcode);
      foreach ($translation->getTranslatableFields() as $name => $items) {
        $others[$langcode][$name] = $items->getValue();
      }
    }
    return $others;
  }

  /**
   * Config the call saved or deleted.
   *
   * @param string $name
   *   The config name.
   * @param array $before
   *   Its data before ([] when it was new).
   * @param array|null $after
   *   Its data after, NULL when deleted.
   */
  public function configChanged(string $name, array $before, ?array $after): void {
    $this->add([
      'kind' => 'config',
      'op' => $after === NULL ? 'deleted' : ($before === [] ? 'made' : 'changed'),
      'name' => $name,
      'data_before' => $before,
      'after' => $after === NULL ? NULL : self::hash($after),
    ]);
  }

  /**
   * A call's record, or NULL when there is none (or it was removed).
   *
   * @return array{call_id: string, time: int, uid: int, changes: array, undone_by?: string}|null
   *   The record.
   */
  public function get(string $callId): ?array {
    $call = $this->entity($callId);
    if ($call === NULL) {
      return NULL;
    }
    $record = [
      'call_id' => $callId,
      'time' => (int) $call->get('created')->value,
      'uid' => (int) $call->get('uid')->target_id,
      'changes' => $call->getChanges(),
    ];
    if ($call->get('state')->value === McpToolCall::UNDONE) {
      $record['undone_by'] = (string) $call->get('undone_by')->value;
    }
    return $record;
  }

  /**
   * The newest calls that changed something, newest first.
   *
   * @return string[]
   *   Call ids.
   */
  public function recent(int $limit): array {
    $storage = $this->entityTypeManager->getStorage('mcp_tool_call');
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('created', 'DESC')->sort('id', 'DESC')->range(0, max(1, $limit))->execute();
    return array_values(array_map(fn($call) => (string) $call->get('call_id')->value, $storage->loadMultiple($ids)));
  }

  /**
   * Marks a call as undone, so it is not undone twice.
   */
  public function markUndone(string $callId, string $byCall): void {
    $call = $this->entity($callId);
    if ($call !== NULL) {
      $call->set('state', McpToolCall::UNDONE)->set('undone_by', $byCall)->save();
    }
  }

  /**
   * Removes the calls older than the keep_days setting.
   *
   * @return int
   *   How many were removed.
   */
  public function removeOld(): int {
    $days = max(1, (int) ($this->configFactory->get('mcp_tools_undo.settings')->get('keep_days') ?: 30));
    $storage = $this->entityTypeManager->getStorage('mcp_tool_call');
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('created', $this->time->getRequestTime() - $days * 86400, '<')->range(0, 500)->execute();
    if ($ids) {
      $storage->delete($storage->loadMultiple($ids));
    }
    return count($ids);
  }

  /**
   * What identifies an entity's state now: its revision, or its values.
   */
  public static function stamp(ContentEntityInterface $entity): array {
    $stamp = ['hash' => self::hash(self::comparable($entity->toArray()))];
    if ($entity instanceof RevisionableInterface && $entity->getEntityType()->isRevisionable()) {
      $stamp['revision'] = (string) $entity->getRevisionId();
    }
    if ($entity instanceof EntityChangedInterface) {
      $stamp['changed'] = (int) $entity->getChangedTime();
    }
    return $stamp;
  }

  /**
   * A hash of data, the same for the same data.
   */
  public static function hash(array $data): string {
    return hash('sha256', serialize(self::sorted($data)));
  }

  /**
   * Values without the ones every save moves on.
   */
  protected static function comparable(array $values): array {
    unset($values['changed'], $values['revision_timestamp'], $values['revision_log'], $values['revision_log_message']);
    return $values;
  }

  /**
   * Data with its keys sorted, at every level.
   */
  protected static function sorted(array $data): array {
    ksort($data);
    foreach ($data as $key => $value) {
      if (is_array($value)) {
        $data[$key] = self::sorted($value);
      }
    }
    return $data;
  }

  /**
   * Adds a change to the running call's record.
   */
  protected function add(array $change): void {
    if (!$this->toolCallContext->isActive() || ($callId = $this->toolCallContext->getCorrelationId()) === NULL) {
      return;
    }
    $call = $this->entity($callId) ?? $this->entityTypeManager->getStorage('mcp_tool_call')->create([
      'call_id' => $callId,
      'uid' => (int) $this->currentUser->id(),
      'created' => $this->time->getCurrentTime(),
    ]);
    $changes = $call->getChanges();
    $changes[] = $change;
    $call->setChanges($changes)->save();
    $this->entityIds[$callId] = (int) $call->id();
  }

  /**
   * The entity of a call, or NULL.
   */
  protected function entity(string $callId): ?McpToolCall {
    $storage = $this->entityTypeManager->getStorage('mcp_tool_call');
    if (isset($this->entityIds[$callId])) {
      $storage->resetCache([$this->entityIds[$callId]]);
      $call = $storage->load($this->entityIds[$callId]);
      if ($call instanceof McpToolCall) {
        return $call;
      }
    }
    $found = $storage->loadByProperties(['call_id' => $callId]);
    $call = reset($found);
    return $call instanceof McpToolCall ? $call : NULL;
  }

}
