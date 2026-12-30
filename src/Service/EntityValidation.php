<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Drupal's validation of an entity, as JSON:API runs it before a save.
 *
 * Only the fields a call gives are held to it, so a value that was wrong
 * before the call does not stop an unrelated change.
 */
final class EntityValidation {

  /**
   * The fields a user may not set, of those given.
   *
   * What an entity is (its id, its type) is never set as a field of one
   * that is there: a page given another type among its fields went past
   * the create access of that type (audit before 1.0.0).
   *
   * @return string[]
   *   The field names, in the order given.
   */
  public static function notEditable(FieldableEntityInterface $entity, array $fieldNames, AccountInterface $account): array {
    $denied = [];
    $identity = self::identity($entity);
    foreach ($fieldNames as $name) {
      if (in_array($name, $identity, TRUE) || ($entity->hasField($name) && !$entity->get($name)->access('edit', $account))) {
        $denied[] = $name;
      }
    }
    return $denied;
  }

  /**
   * The fields that say which entity this is.
   *
   * A new one may be given a uuid, and its type is what create access was
   * asked for: the caller of this checks that.
   *
   * @return string[]
   *   The field names.
   */
  public static function identity(FieldableEntityInterface $entity): array {
    $keys = $entity->isNew() ? ['id', 'revision'] : ['id', 'revision', 'uuid', 'bundle'];
    return array_values(array_filter(array_map(static fn(string $key) => $entity->getEntityType()?->getKey($key), $keys)));
  }

  /**
   * What is wrong with the given fields, or NULL when nothing is.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity, with the call's values set.
   * @param string[]|null $fieldNames
   *   The fields the call set, or NULL for all (a new entity).
   */
  public static function problem(FieldableEntityInterface $entity, ?array $fieldNames = NULL): ?string {
    if (($names = EntityReferences::nameForId($entity, $fieldNames)) !== NULL) {
      return $names;
    }
    // A new one has its fields' default values too, in formats its user may
    // not have: Drupal's form saves those.
    if ($entity->isNew() && ($problem = TextFormatUse::problem($entity, NULL)) !== NULL) {
      return 'Nothing was saved. ' . $problem;
    }
    $violations = $entity->validate();
    if ($fieldNames !== NULL) {
      $violations->filterByFields(array_diff(array_keys($entity->getFieldDefinitions()), $fieldNames));
    }
    $lines = [];
    foreach ($violations as $violation) {
      $path = (string) $violation->getPropertyPath();
      if ($entity->isNew() && TextFormatUse::decides($entity, $path)) {
        continue;
      }
      $lines[] = ($path !== '' ? strtok($path, '.') . ': ' : '') . strip_tags((string) $violation->getMessage());
    }
    return $lines === [] ? NULL : 'Nothing was saved. ' . implode(' ', array_unique($lines));
  }

}
