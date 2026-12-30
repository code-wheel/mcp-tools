<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\file\FileInterface;

/**
 * Whether the caller may use the files an entity refers to.
 *
 * Drupal's file widget takes a file by its id only when the user may
 * download it. A tool took any id, and a private file that is in a media
 * item or a page is given to everyone who may see that: a caller could
 * publish a file they could not read (audit before 1.0.0).
 */
final class FileReferences {

  /**
   * Why a file the save adds is refused, or NULL when all are fine.
   *
   * What the entity referred to before stays, in any of its languages. One
   * that comes back with its own id is an undo of a delete (EntityValidation
   * refuses an id a caller gives): it gets back the files it had.
   */
  public static function problem(FieldableEntityInterface $entity, ?FieldableEntityInterface $original): ?string {
    if (!EntityAccess::applies() || ($entity->isNew() && $entity->id() !== NULL)) {
      return NULL;
    }
    foreach (EntityLanguages::of($entity) as $version) {
      foreach ($version->getFields(FALSE) as $name => $items) {
        if ($items->getFieldDefinition()->getFieldStorageDefinition()->getSetting('target_type') !== 'file') {
          continue;
        }
        $had = NULL;
        foreach ($items as $item) {
          $file = $item->entity;
          if (!$file instanceof FileInterface || $file->isNew() || $file->access('download')) {
            continue;
          }
          $had ??= self::files($original, (string) $name);
          if (!in_array((string) $file->id(), $had, TRUE)) {
            return sprintf('%s: this user may not use file %d. Drupal decides this by who may download it.', $name, $file->id());
          }
        }
      }
    }
    return NULL;
  }

  /**
   * The files a field referred to, in every language.
   *
   * @return string[]
   *   Their ids.
   */
  private static function files(?FieldableEntityInterface $original, string $name): array {
    $ids = [];
    foreach ($original === NULL ? [] : EntityLanguages::of($original) as $version) {
      if ($version->hasField($name)) {
        $ids = array_merge($ids, array_map('strval', array_column($version->get($name)->getValue(), 'target_id')));
      }
    }
    return $ids;
  }

}
