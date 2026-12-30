<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\TypedData\TranslatableInterface;

/**
 * An entity in each language it has.
 *
 * Its fields, and Drupal's validation, are those of one language. A save
 * writes them all: a check of one language says nothing of a translation
 * that is saved with it.
 */
final class EntityLanguages {

  /**
   * The entity in each of its languages.
   *
   * @return \Drupal\Core\Entity\FieldableEntityInterface[]
   *   The entity itself where it has no languages.
   */
  public static function of(FieldableEntityInterface $entity): array {
    if (!$entity instanceof TranslatableInterface) {
      return [$entity];
    }
    return array_map(static fn(string $langcode): FieldableEntityInterface => $entity->getTranslation($langcode), array_map('strval', array_keys($entity->getTranslationLanguages()))) ?: [$entity];
  }

}
