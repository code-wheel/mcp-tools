<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableRevisionableStorageInterface;
use Drupal\Core\TypedData\TranslatableInterface;

/**
 * The newest revision of an entity: the one an editor works on.
 *
 * The tools loaded the published (default) revision. With a newer draft
 * waiting, "publish" answered "already published" and left the draft, and
 * an edit was saved on top of the published text and buried the draft.
 * Drupal's moderation form and its "Latest version" tab use the newest.
 *
 * With more than one language each has its own waiting draft, as Drupal's
 * own edit form takes it (EntityRepository::getActive()): the newest
 * revision of all may hold another language's draft. An edit is
 * made with createRevision(), which takes the other languages from what is
 * live, so one language's draft neither goes live with another's edit nor
 * is lost under it (2026-11-27).
 */
final class LatestRevision {

  /**
   * The newest revision, or the entity where it has no revisions, or NULL.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param string $entityTypeId
   *   The entity type.
   * @param int|string $id
   *   The entity's ID.
   * @param string|null $langcode
   *   The language of the version wanted; NULL for the source language.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The newest revision, in that language where it has it.
   */
  public static function load(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId, int|string $id, ?string $langcode = NULL): ?EntityInterface {
    $storage = $entityTypeManager->getStorage($entityTypeId);
    if (!$storage instanceof RevisionableStorageInterface) {
      return $storage->load($id);
    }
    // In Live, with Workspaces on, the newest revision may be one a
    // workspace stages: core's lookups are limited to a workspace only
    // inside one. Taken as the version to edit, a workspace's staged
    // content went live (found 2026-11-28). A staged revision carries its
    // workspace's name, and those are left out. A draft that a workflow
    // holds in Live carries none and is still the version to edit: up to
    // 1.0.0-beta36 what is live was taken here, and an edit buried such a
    // draft.
    $staged = self::liveBesideWorkspaces($entityTypeManager, $entityTypeId)
      ? $entityTypeManager->getDefinition($entityTypeId)->getRevisionMetadataKey('workspace')
      : NULL;
    $revisionId = $staged ? self::newestOfLive($storage, $entityTypeManager->getDefinition($entityTypeId), $id, $staged) : $storage->getLatestRevisionId($id);
    $newest = $revisionId !== NULL ? $storage->loadRevision($revisionId) : $storage->load($id);
    if ($newest === NULL || !$storage instanceof TranslatableRevisionableStorageInterface || !$newest instanceof TranslatableInterface) {
      return $newest;
    }
    // One language: the newest revision is that language's.
    $live = $storage->load($id);
    $languages = count($newest->getTranslationLanguages()) > 1
      || ($live instanceof TranslatableInterface && count($live->getTranslationLanguages()) > 1);
    if ($langcode === NULL && !$languages) {
      return $newest;
    }
    $langcode ??= $newest->getUntranslated()->language()->getId();
    $own = $storage->getLatestTranslationAffectedRevisionId($id, $langcode);
    $revision = $own !== NULL ? $storage->loadRevision($own) : NULL;
    // The language's own newest revision counts only while it waits. One
    // that was live and has been followed by another (an edit of another
    // language) holds nothing newer than what is live: taken as the version
    // to edit, the edit was saved as a revision that waits, on a site with
    // no moderation to publish it (found 2026-11-28). Core's
    // EntityRepository::getLatestTranslationAffectedRevision() has the same
    // rule.
    if (!$revision instanceof RevisionableInterface || ($revision->wasDefaultRevision() && !$revision->isDefaultRevision())) {
      $revision = $newest;
    }
    // Nor one a workspace stages, seen from Live.
    elseif ($staged && $revision instanceof ContentEntityInterface && $revision->hasField($staged) && !$revision->get($staged)->isEmpty()) {
      $revision = $newest;
    }
    return $revision instanceof TranslatableInterface && $revision->hasTranslation($langcode) ? $revision->getTranslation($langcode) : $revision;
  }

  /**
   * The new revision to edit and save: of the newest, in one language.
   *
   * The other languages of a waiting draft come from what is live, as in
   * Drupal's own edit form, so their drafts stay theirs.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param string $entityTypeId
   *   The entity type.
   * @param int|string $id
   *   The entity's ID.
   * @param string|null $langcode
   *   The language of the version to edit; NULL for the source language.
   * @param bool $asADraftWhereNeeded
   *   Whether the edit becomes a draft where the user may not keep the
   *   state. FALSE for a call that sets the state itself.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   A new revision, not saved, or the entity where it has no revisions.
   */
  public static function forEdit(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId, int|string $id, ?string $langcode = NULL, bool $asADraftWhereNeeded = TRUE): ?EntityInterface {
    $active = self::load($entityTypeManager, $entityTypeId, $id, $langcode);
    $storage = $entityTypeManager->getStorage($entityTypeId);
    // Every content entity has the interfaces; the entity type says whether
    // it keeps revisions. A user has none, and was asked for one.
    if (!$active instanceof RevisionableInterface || !$storage instanceof RevisionableStorageInterface || !$active->getEntityType()->isRevisionable()) {
      return $active;
    }
    $revision = $storage->createRevision($active, $active->isDefaultRevision());
    if ($asADraftWhereNeeded && $revision instanceof ContentEntityInterface) {
      self::draftWhereTheStateIsNotTheirs($revision);
    }
    return $revision;
  }

  /**
   * The newest revision that no workspace stages, or NULL.
   */
  private static function newestOfLive(RevisionableStorageInterface $storage, EntityTypeInterface $type, int|string $id, string $workspaceKey): int|string|null {
    $found = $storage->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition((string) $type->getKey('id'), $id)
      ->notExists($workspaceKey)
      ->sort((string) $type->getKey('revision'), 'DESC')
      ->range(0, 1)
      ->execute();
    return $found === [] ? NULL : array_key_first($found);
  }

  /**
   * Whether this is Live on a site with Workspaces, for a type it stages.
   */
  private static function liveBesideWorkspaces(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId): bool {
    if (!\Drupal::hasService('workspaces.manager') || !\Drupal::hasService('workspaces.information') || \Drupal::service('workspaces.manager')->hasActiveWorkspace()) {
      return FALSE;
    }
    $type = $entityTypeManager->getDefinition($entityTypeId, FALSE);
    return $type !== NULL && \Drupal::service('workspaces.information')->isEntityTypeSupported($type);
  }

  /**
   * Makes an edit a draft where the user may not keep the content's state.
   *
   * An edit keeps the state of what it starts from. On published content
   * keeping "published" is a transition of its own, and a user who may
   * only make drafts may not use it. Drupal's edit form then offers only
   * the states the user may move to, and the edit becomes a draft. The
   * tools do the same: the first state the user may move to that is not a
   * published one. Where there is none, the state stays, and the save is
   * refused for it (SaveGuard).
   */
  private static function draftWhereTheStateIsNotTheirs(ContentEntityInterface $revision): void {
    if (!\Drupal::hasService('content_moderation.moderation_information') || !\Drupal::hasService('content_moderation.state_transition_validation')) {
      return;
    }
    $information = \Drupal::service('content_moderation.moderation_information');
    if (!$information->isModeratedEntity($revision) || !$revision->hasField('moderation_state')) {
      return;
    }
    $workflow = $information->getWorkflowForEntity($revision);
    $type = $workflow?->getTypePlugin();
    $now = (string) $revision->get('moderation_state')->value;
    if ($type === NULL || $now === '' || !$type->hasState($now)) {
      return;
    }
    $validation = \Drupal::service('content_moderation.state_transition_validation');
    $user = \Drupal::currentUser();
    $state = $type->getState($now);
    // A state with no transition to itself (archived in core's editorial
    // workflow) cannot be kept by anyone, and asking whether it may threw:
    // every edit of such content failed (found 2026-11-28).
    if ($type->hasTransitionFromStateToState($now, $now) && $validation->isTransitionValid($workflow, $state, $state, $user, $revision)) {
      return;
    }
    foreach ($validation->getValidTransitions($revision, $user) as $transition) {
      $to = $transition->to();
      if (!$to->isDefaultRevisionState() && !(method_exists($to, 'isPublishedState') && $to->isPublishedState())) {
        $revision->set('moderation_state', $to->id());
        return;
      }
    }
  }

}
