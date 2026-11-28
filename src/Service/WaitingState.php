<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\ContentEntityInterface;

/**
 * The state a version of moderated content waits in, not live.
 *
 * A restored revision or a new translation of published content took the
 * published state with it and went live past the workflow. The workflow's
 * state for new content, or else another that is neither published nor a
 * default revision (draft, review; not archived). getInitialState() gives
 * "published" for published content, so it is not used.
 */
final class WaitingState {

  /**
   * The waiting state's ID, or NULL.
   *
   * NULL when the entity is not moderated, or its workflow has no such
   * state.
   *
   * @param object|null $moderationInformation
   *   The service content_moderation.moderation_information, when the
   *   module is on.
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The version about to be saved.
   *
   * @return string|null
   *   The state's ID.
   */
  public static function of(?object $moderationInformation, ContentEntityInterface $entity): ?string {
    if ($moderationInformation === NULL || !$moderationInformation->isModeratedEntity($entity)) {
      return NULL;
    }
    $type = $moderationInformation->getWorkflowForEntity($entity)->getTypePlugin();
    $first = (string) ($type->getConfiguration()['default_moderation_state'] ?? 'draft');
    foreach (array_merge([$first], array_keys($type->getStates())) as $id) {
      if ($type->hasState($id) && !$type->getState($id)->isPublishedState() && !$type->getState($id)->isDefaultRevisionState()) {
        return (string) $id;
      }
    }
    return NULL;
  }

}
