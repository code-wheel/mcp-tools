<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * What an entity holds from the site itself, before a tool saves it.
 *
 * An undo, an older revision and a copy save texts the caller did not write.
 * A new entity has no original to find them in, and that of an older
 * revision is what is live now, so TextFormatUse took them for the
 * caller's. What is set after keep() is compared with what was kept, as with
 * an original. Texts only: a file is held to who may download it, also in a
 * copy, or its maker would have it.
 */
final class StoredValues {

  /**
   * The entities as they were when kept, by the entity that is saved.
   *
   * @var \WeakMap<\Drupal\Core\Entity\EntityInterface, \Drupal\Core\Entity\FieldableEntityInterface>|null
   */
  private static ?\WeakMap $kept = NULL;

  /**
   * Keeps what an entity holds now as the site's own.
   *
   * Only for values the site gave: never after a value of the call was set.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity, the same object that is saved.
   */
  public static function keep(EntityInterface $entity): void {
    if (!$entity instanceof FieldableEntityInterface) {
      return;
    }
    self::$kept ??= new \WeakMap();
    self::$kept[$entity] = clone $entity;
  }

  /**
   * The entity as it was kept, or NULL.
   */
  public static function of(FieldableEntityInterface $entity): ?FieldableEntityInterface {
    return self::$kept[$entity] ?? NULL;
  }

}
