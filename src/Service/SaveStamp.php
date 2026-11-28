<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Session\AccountProxyInterface;

/**
 * Who and when, on every new revision a tool call saves.
 *
 * Drupal's forms put the acting user and the time on each new revision. A
 * tool that makes a new revision in code gets neither: the revision kept
 * the author and the date of the one before, so the history named the
 * wrong person. Two of eight tools set them by hand. This is the one rule,
 * from hook_entity_presave, beside SaveGuard. What a caller set itself is
 * left alone, and so is every save outside a tool call.
 *
 * The "created" and "changed" times need no stamp: each call starts with
 * the request time of now (McpToolCallContext::enter()).
 */
final class SaveStamp {

  public function __construct(
    private readonly McpToolCallContext $toolCallContext,
    private readonly TimeInterface $time,
    private readonly AccountProxyInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Stamps the entity before it is saved.
   */
  public function stamp(EntityInterface $entity): void {
    if (!$this->toolCallContext->isActive() || !$entity instanceof ContentEntityInterface) {
      return;
    }
    try {
      $this->revision($entity, $this->time->getCurrentTime());
    }
    catch (\Throwable $e) {
      // A stamp is never a reason for a save to fail.
    }
  }

  /**
   * A new revision of what was there: the acting user, and now.
   */
  private function revision(ContentEntityInterface $entity, int $now): void {
    if ($entity->isNew() || !$entity instanceof RevisionLogInterface || !$entity->getEntityType()->isRevisionable() || !$entity->isNewRevision()) {
      return;
    }
    // What the caller did not set is still what the loaded revision has.
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    $loadedId = $entity->getLoadedRevisionId();
    $loaded = $loadedId && $storage instanceof RevisionableStorageInterface ? $storage->loadRevision($loadedId) : NULL;
    if (!$loaded instanceof RevisionLogInterface) {
      return;
    }
    if ((int) $entity->getRevisionCreationTime() === (int) $loaded->getRevisionCreationTime()) {
      $entity->setRevisionCreationTime($now);
    }
    if ((int) $entity->getRevisionUserId() === (int) $loaded->getRevisionUserId()) {
      $entity->setRevisionUserId((int) $this->currentUser->id());
    }
  }

}
