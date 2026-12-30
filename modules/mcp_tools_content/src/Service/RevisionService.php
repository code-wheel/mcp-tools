<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\StoredValues;
use Drupal\mcp_tools\Service\WaitingState;
use Drupal\node\NodeInterface;

/**
 * The revisions of content: listed, compared, and one restored.
 *
 * Undo answers for what a tool call did. An earlier version made by a
 * person had no way back. Restoring makes a new revision from the old one,
 * as Drupal's own revert form does; access is Drupal's revision access.
 */
class RevisionService {

  /**
   * Fields every revision has its own value of: not a change of content.
   */
  private const BOOKKEEPING = [
    'nid', 'uuid', 'vid', 'langcode', 'default_langcode', 'changed', 'revision_timestamp', 'revision_uid',
    'revision_log', 'revision_default', 'revision_translation_affected', 'moderation_state',
  ];

  /**
   * How much of a value a comparison shows.
   */
  private const SHOWN = 300;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountProxyInterface $currentUser,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected TimeInterface $time,
    protected ?ModerationInformationInterface $moderationInformation = NULL,
  ) {}

  /**
   * The revisions of a node, newest first.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function listRevisions(int $nid, int $limit = 20, ?string $langcode = NULL): array {
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if (!$node instanceof NodeInterface) {
      return ['success' => FALSE, 'error' => "Content with ID $nid not found."];
    }
    if (($denied = EntityAccess::denied($node, 'view all revisions')) !== NULL) {
      return $denied;
    }
    $language = $this->languageOf($node, $langcode);
    if (is_array($language)) {
      return $language;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    // Content in more than one language: each has its own revisions, as on
    // Drupal's own revision page. The list was every revision with the
    // source language's title.
    $others = array_values(array_diff(array_keys($node->getTranslationLanguages()), [$language]));
    $perLanguage = $others !== [] || $language !== $node->getUntranslated()->language()->getId();
    $ids = $perLanguage ? $this->revisionsOfLanguage($nid, $language) : $this->allRevisionsOf($nid);
    $latest = $perLanguage ? (int) ($ids[0] ?? 0) : (int) $storage->getLatestRevisionId($nid);
    $live = $perLanguage ? $this->liveRevisionOf($ids) : (int) $node->getRevisionId();
    $revisions = [];
    $seen = NULL;
    foreach (array_slice($ids, 0, max(1, $limit)) as $id) {
      $revision = $storage->loadRevision($id);
      if ($revision->hasTranslation($language)) {
        $revision = $revision->getTranslation($language);
      }
      // As Drupal's history page: dates, authors and log messages on
      // "view all revisions", a revision's content only for a user who may
      // see it ("view revision" asks whether they may see the content).
      $visible = EntityAccess::denied($revision, 'view revision') === NULL;
      $seen ??= $visible ? (string) $revision->getTitle() : NULL;
      $revisions[] = [
        'revision_id' => (int) $id,
        'time' => date('Y-m-d H:i:s', (int) $revision->getRevisionCreationTime()),
        'author' => (string) ($revision->getRevisionUser()?->getDisplayName() ?? ''),
        'log' => (string) $revision->getRevisionLogMessage(),
        'title' => $visible ? (string) $revision->getTitle() : NULL,
        'current' => (int) $id === $live,
        'latest' => (int) $id === $latest,
        'published' => $revision->isPublished(),
      ];
    }
    $message = count($ids) . ' revisions of ' . ($seen !== NULL ? "'$seen'" : "content $nid") . ', newest first. current is what is live.'
      . ($seen === NULL ? ' Titles are left out: this user may not see this content.' : '');
    if ($perLanguage) {
      $message .= " These are the ones that changed the '$language' version."
        . ($others !== [] ? ' Each language has its own: give language for ' . implode(', ', $others) . '.' : '');
    }
    return [
      'success' => TRUE,
      'data' => [
        'nid' => $nid,
        'language' => $language,
        'total' => count($ids),
        'revisions' => $revisions,
        'message' => $message,
      ],
    ];
  }

  /**
   * The language a call is about: the one given, or the source language.
   *
   * @return string|array
   *   The language code, or a refusal when the content has no such version.
   */
  private function languageOf(NodeInterface $node, ?string $langcode): string|array {
    if ($langcode === NULL || $langcode === '') {
      return $node->getUntranslated()->language()->getId();
    }
    // A version that waits as a draft is not in what is live.
    $newest = LatestRevision::load($this->entityTypeManager, 'node', (int) $node->id(), $langcode);
    if (!$node->hasTranslation($langcode) && !($newest instanceof NodeInterface && $newest->language()->getId() === $langcode)) {
      return [
        'success' => FALSE,
        'error' => sprintf("Content %d has no '%s' version. Its languages: %s.", $node->id(), $langcode, implode(', ', array_keys($node->getTranslationLanguages()))),
      ];
    }
    return $langcode;
  }

  /**
   * All revisions of a node, newest first.
   *
   * @return int[]
   *   Revision IDs.
   */
  private function allRevisionsOf(int $nid): array {
    $found = $this->entityTypeManager->getStorage('node')->getQuery()
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition('nid', $nid)
      ->sort('vid', 'DESC')
      ->execute();
    return array_map('intval', array_keys($found));
  }

  /**
   * The revisions that changed one language of a node, newest first.
   *
   * @return int[]
   *   Revision IDs.
   */
  private function revisionsOfLanguage(int $nid, string $langcode): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $found = $storage->getQuery()
      ->allRevisions()
      ->accessCheck(FALSE)
      ->condition('nid', $nid)
      ->condition('revision_translation_affected', 1, '=', $langcode)
      ->sort('vid', 'DESC')
      ->execute();
    return array_map('intval', array_keys($found));
  }

  /**
   * The one of these revisions whose values are live: the newest that was.
   *
   * @param int[] $ids
   *   Revision IDs of one language, newest first.
   */
  private function liveRevisionOf(array $ids): int {
    $storage = $this->entityTypeManager->getStorage('node');
    foreach ($ids as $id) {
      $revision = $storage->loadRevision($id);
      if ($revision !== NULL && ($revision->isDefaultRevision() || $revision->wasDefaultRevision())) {
        return (int) $id;
      }
    }
    return 0;
  }

  /**
   * The fields that differ between two revisions of a node.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function compareRevisions(int $nid, int $from, int $to, ?string $langcode = NULL): array {
    $revisions = $this->revisionsOf($nid, [$from, $to]);
    if (isset($revisions['error'])) {
      return $revisions;
    }
    // In one language: the one given, or the source language.
    if ($langcode !== NULL && $langcode !== '') {
      foreach ([$from, $to] as $id) {
        if (!$revisions[$id]->hasTranslation($langcode)) {
          return ['success' => FALSE, 'error' => "Revision $id has no '$langcode' version."];
        }
        $revisions[$id] = $revisions[$id]->getTranslation($langcode);
      }
    }
    // Field text is a revision's content: Drupal shows it only to a user
    // who may see that revision ("view revision"), not on "view all
    // revisions" alone. Asked of the language shown: it was asked of the
    // source language, and an unpublished translation was shown (audit of
    // 1.0.0-beta43).
    foreach ([$from, $to] as $id) {
      if (($denied = EntityAccess::denied($revisions[$id], 'view revision')) !== NULL) {
        return $denied;
      }
    }
    $changes = [];
    foreach ($revisions[$to]->getFields() as $name => $items) {
      if (in_array($name, self::BOOKKEEPING, TRUE) || !$revisions[$from]->hasField($name)) {
        continue;
      }
      // A field the user may not see on the site is not shown here.
      if (EntityAccess::applies() && !$items->access('view')) {
        continue;
      }
      $before = $revisions[$from]->get($name)->getValue();
      $after = $items->getValue();
      if ($before != $after) {
        $changes[$name] = ['from' => self::shown($before), 'to' => self::shown($after)];
      }
    }
    return [
      'success' => TRUE,
      'data' => [
        'nid' => $nid,
        'changes' => $changes,
        'message' => $changes === [] ? "Revisions $from and $to hold the same content." : count($changes) . " fields differ from revision $from to $to: " . implode(', ', array_keys($changes)) . '.',
      ],
    ];
  }

  /**
   * A new revision made from an old one, as Drupal's revert form does.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function restoreRevision(int $nid, int $revisionId, ?string $langcode = NULL): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }
    $revisions = $this->revisionsOf($nid, [$revisionId]);
    if (isset($revisions['error'])) {
      return $revisions;
    }
    $old = $revisions[$revisionId];
    // One language is restored: the one given, or the source language.
    // createRevision() takes that one from the old revision and the others
    // from what is live. The tool said "every language" and restored the
    // source language: a revision that changed French only was "restored"
    // with nothing put back.
    $live = $this->entityTypeManager->getStorage('node')->load($nid);
    $language = $live instanceof NodeInterface ? $this->languageOf($live, $langcode) : $old->language()->getId();
    if (is_array($language)) {
      return $language;
    }
    $several = count($old->getTranslationLanguages()) > 1 || ($live instanceof NodeInterface && count($live->getTranslationLanguages()) > 1);
    if ($several) {
      if (!$old->hasTranslation($language)) {
        return ['success' => FALSE, 'error' => "Revision $revisionId has no '$language' version. Nothing was saved."];
      }
      $old = $old->getTranslation($language);
      if (!$old->isRevisionTranslationAffected()) {
        $changed = array_keys(array_filter($old->getTranslationLanguages(), static fn($l): bool => (bool) $old->getTranslation($l->getId())->isRevisionTranslationAffected()));
        return [
          'success' => FALSE,
          'error' => "Revision $revisionId did not change the '$language' version"
            . ($changed !== [] ? ' (it changed: ' . implode(', ', $changed) . '). Give language to restore that one.' : '.')
            . ' mcp_content_list_revisions with language lists the revisions of one language. Nothing was saved.',
        ];
      }
      if ($revisionId === $this->liveRevisionOf($this->revisionsOfLanguage($nid, $language))) {
        return [
          'success' => FALSE,
          'error' => "Revision $revisionId is what is live now in '$language': there is nothing to restore. mcp_content_list_revisions lists the others.",
        ];
      }
    }
    if (!$several && $old->isDefaultRevision()) {
      return [
        'success' => FALSE,
        'error' => "Revision $revisionId is what is live now: there is nothing to restore. mcp_content_list_revisions lists the others.",
      ];
    }
    if (($denied = EntityAccess::denied($old, 'revert revision')) !== NULL) {
      return $denied;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $new = $storage->createRevision($old);
    StoredValues::keep($new);
    $now = $this->time->getCurrentTime();
    $new->setChangedTime($now);
    $new->setRevisionCreationTime($now);
    $new->setRevisionUserId((int) $this->currentUser->id());
    $new->setRevisionLogMessage("Restored from revision $revisionId via MCP Tools.");
    $moderated = $this->moderationInformation !== NULL && $this->moderationInformation->isModeratedEntity($new);
    if ($moderated) {
      // The workflow decides what goes live: the restored version waits
      // as a draft, as an edit of moderated content does.
      $draft = WaitingState::of($this->moderationInformation, $new);
      if ($draft === NULL) {
        return [
          'success' => FALSE,
          'error' => 'This workflow has no state for a version that waits, so a restore would go live past it. Nothing was saved.',
        ];
      }
      $new->set('moderation_state', $draft);
    }
    $new->save();
    $this->auditLogger->logSuccess('restore_revision', 'node', (string) $nid, [
      'from_revision' => $revisionId,
      'revision_id' => (int) $new->getRevisionId(),
    ]);
    $message = "Revision $revisionId of '" . $new->getTitle() . "'" . ($several ? " ('$language')" : '') . ' was restored as the new revision ' . $new->getRevisionId() . '.'
      . ($several ? ' The other languages are as they were.' : '');
    if ($moderated) {
      $message .= ' It is a draft that waits; what is live has not changed. Publish it with mcp_moderation_set_state.';
    }
    return [
      'success' => TRUE,
      'data' => [
        'nid' => $nid,
        'revision_id' => (int) $new->getRevisionId(),
        'language' => $language,
        'title' => (string) $new->getTitle(),
        'draft' => $moderated,
        'message' => $message,
      ],
    ];
  }

  /**
   * The revisions asked for, each of this node, or a refusal.
   *
   * @return array
   *   Revisions keyed by ID, or ['success' => FALSE, 'error' => ...].
   */
  private function revisionsOf(int $nid, array $ids): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $found = [];
    foreach ($ids as $id) {
      $revision = $storage->loadRevision($id);
      if (!$revision instanceof NodeInterface || (int) $revision->id() !== $nid) {
        return [
          'success' => FALSE,
          'error' => "Revision $id is not a revision of content $nid. mcp_content_list_revisions lists its revisions.",
        ];
      }
      $found[$id] = $revision;
    }
    return $found;
  }

  /**
   * A field value as a reader takes it in: one value plain, cut to length.
   */
  private static function shown(array $value): mixed {
    if (count($value) === 1 && count($value[0]) === 1 && is_scalar(reset($value[0]))) {
      $value = reset($value[0]);
    }
    elseif (count($value) === 1 && isset($value[0]['value']) && is_string($value[0]['value'])) {
      $value = $value[0]['value'];
    }
    if (is_string($value)) {
      return mb_strlen($value) > self::SHOWN ? mb_substr($value, 0, self::SHOWN) . '...' : $value;
    }
    $json = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return mb_strlen($json) > self::SHOWN ? mb_substr($json, 0, self::SHOWN) . '...' : $value;
  }

}
