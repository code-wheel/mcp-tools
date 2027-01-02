<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;

/**
 * The content a config change takes with it.
 *
 * Deleting some config deletes content too, by Drupal's own cascade: a type
 * its items (a content type its nodes, a webform its submissions) and its
 * fields, a field its values, a menu its links, and a role is taken off its
 * users. In config-only mode, with content not allowed, such a change is
 * refused while there is content at stake. Counted are drafts and items in
 * the trash too: both are lost with it.
 *
 * Comments are counted on every bundle with a comment field of that name:
 * Drupal's hook for a deleted comment field is meant to delete them all. It
 * asks for the wrong entity type (11.5.1 and 12.0.1) and finds none, so
 * they stay, without a field. The refusal keeps to the safe side; the
 * question says what happens.
 */
final class ContentAtStake {

  /**
   * How many content items deleting this config entity deletes or changes.
   */
  public static function count(EntityTypeManagerInterface $entityTypeManager, ConfigEntityInterface $entity): int {
    $bundleOf = $entity->getEntityType()->getBundleOf();
    if ($bundleOf !== NULL && $entityTypeManager->hasDefinition($bundleOf)) {
      $key = $entityTypeManager->getDefinition($bundleOf)->getKey('bundle');
      return ($key ? self::query($entityTypeManager, $bundleOf, [$key => $entity->id()]) : 0)
        + self::commentsOfBundle($entityTypeManager, $bundleOf, (string) $entity->id());
    }
    if ($entity instanceof FieldConfigInterface || $entity instanceof FieldStorageConfigInterface) {
      $target = $entity->getTargetEntityTypeId();
      // By entity type and field name, on every bundle.
      if ($entity->getType() === 'comment') {
        return self::comments($entityTypeManager, $target, $entity->getName());
      }
      $key = $entity instanceof FieldConfigInterface ? $entityTypeManager->getDefinition($target)->getKey('bundle') : NULL;
      return self::query($entityTypeManager, $target, $key ? [$key => $entity->getTargetBundle()] : [], $entity->getName());
    }
    return match ($entity->getEntityTypeId()) {
      'menu' => $entityTypeManager->hasDefinition('menu_link_content') ? self::query($entityTypeManager, 'menu_link_content', ['menu_name' => $entity->id()]) : 0,
      'user_role' => self::query($entityTypeManager, 'user', ['roles' => $entity->id()]),
      default => 0,
    };
  }

  /**
   * What a person is told of the content before the delete, or NULL.
   *
   * Nothing for a user Drupal would refuse the delete: the call is refused,
   * and they are not told a count.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $entity
   *   The config that is to be deleted.
   * @param bool $force
   *   Whether the call forces the delete of a content type with content.
   */
  public static function question(EntityTypeManagerInterface $entityTypeManager, ConfigEntityInterface $entity, bool $force = FALSE): ?string {
    $field = $entity instanceof FieldConfigInterface || $entity instanceof FieldStorageConfigInterface;
    $type = $entity->getEntityTypeId();
    // Other types with bundles are not deleted while they have content.
    if (!$field && !in_array($type, ['node_type', 'webform', 'menu', 'user_role'], TRUE)) {
      return NULL;
    }
    try {
      if (EntityAccess::denied($entity, 'delete') !== NULL) {
        return NULL;
      }
      $count = self::count($entityTypeManager, $entity);
      if ($count === 0) {
        return NULL;
      }
      $comments = $type === 'node_type' ? self::commentsOfBundle($entityTypeManager, 'node', (string) $entity->id()) : 0;
      if ($field && $entity->getType() === 'comment') {
        return "$count comment(s) are in comment fields of this name, on all types. Those on this type are no longer shown, and may be deleted with it.";
      }
      if ($field) {
        $what = ($entityTypeManager->getDefinition($entity->getTargetEntityTypeId())->isRevisionable() ? 'stored revision(s) with a value in this field' : 'item(s) with a value in this field');
        return "$count $what are deleted with it.";
      }
    }
    catch (\Throwable) {
      return 'How much content goes with it could not be counted.';
    }
    return match ($type) {
      'node_type' => match (TRUE) {
        // Only comments on other types, which stay.
        $count === $comments => NULL,
        $force => ($count - $comments) . ' content item(s) of this type are deleted with it' . ($comments > 0 ? ', with their comments' : '') . ', up to 200 in one call.',
        default => 'It has ' . ($count - $comments) . ' content item(s). Without force the call is refused while there is content of this type.',
      },
      'webform' => "$count submission(s) are deleted with it.",
      'menu' => "$count menu link(s) are deleted with it.",
      default => "$count account(s) have this role and lose it.",
    };
  }

  /**
   * The refusal when config-only mode does not allow it, or NULL.
   *
   * @param \Drupal\mcp_tools\Service\AccessManager $accessManager
   *   The access manager.
   * @param int $count
   *   How many content items the change deletes or changes.
   * @param string $what
   *   What they are, for the answer.
   */
  public static function refusal(AccessManager $accessManager, int $count, string $what): ?array {
    if ($count === 0 || $accessManager->isWriteKindAllowed(AccessManager::WRITE_KIND_CONTENT)) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => sprintf('This would delete or change content (%d %s), and config-only mode does not allow content changes. Nothing was changed.', $count, $what),
      'code' => 'ACCESS_DENIED',
    ];
  }

  /**
   * How many items of a type only the trash holds.
   *
   * The Trash module hides them from every query, and a restore brings them
   * back: a type that has them is in use, though a plain count finds none.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param string $entityTypeId
   *   The content entity type.
   * @param array<string, mixed> $conditions
   *   What the items have, such as their bundle.
   * @param int $visible
   *   How many a plain query finds.
   */
  public static function onlyInTrash(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId, array $conditions, int $visible): int {
    return max(0, self::query($entityTypeManager, $entityTypeId, $conditions) - $visible);
  }

  /**
   * How many comments the comment fields of a bundle have, on every bundle.
   */
  private static function commentsOfBundle(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId, string $bundle): int {
    if (!$entityTypeManager->hasDefinition('field_config')) {
      return 0;
    }
    $fields = $entityTypeManager->getStorage('field_config')->loadByProperties([
      'entity_type' => $entityTypeId,
      'bundle' => $bundle,
      'field_type' => 'comment',
    ]);
    $count = 0;
    foreach ($fields as $field) {
      $count += self::comments($entityTypeManager, $entityTypeId, $field->getName());
    }
    return $count;
  }

  /**
   * How many comments a comment field has, on every bundle.
   */
  private static function comments(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId, string $fieldName): int {
    if (!$entityTypeManager->hasDefinition('comment')) {
      return 0;
    }
    return self::query($entityTypeManager, 'comment', [
      'entity_type' => $entityTypeId,
      'field_name' => $fieldName,
    ]);
  }

  /**
   * How many items match, whoever may see them, trash included.
   *
   * With a field, every revision is looked at: a value only in a draft is
   * lost too, and so the number is of revisions.
   */
  private static function query(EntityTypeManagerInterface $entityTypeManager, string $entityTypeId, array $conditions, ?string $withField = NULL): int {
    $query = $entityTypeManager->getStorage($entityTypeId)->getQuery()->accessCheck(FALSE);
    // Trash hides its items from every query, and a restore brings them back.
    $query->addMetaData('trash', 'ignore');
    if ($withField !== NULL && $entityTypeManager->getDefinition($entityTypeId)->isRevisionable()) {
      $query->allRevisions();
    }
    foreach ($conditions as $field => $value) {
      $query->condition($field, $value);
    }
    if ($withField !== NULL) {
      $query->exists($withField);
    }
    return (int) $query->count()->execute();
  }

}
