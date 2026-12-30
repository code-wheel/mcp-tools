<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Whether the caller may use the text formats of the texts a save writes.
 *
 * Drupal's form locks a text whose format the user may not use. Its
 * validation says "this format is not a valid choice" of such a text whether
 * or not the text was changed, so a save guard that drops what was wrong
 * before let a new text through: a script in a description an administrator
 * had written in full_html (audit before 1.0.0).
 */
final class TextFormatUse {

  /**
   * Why a text the save writes is refused, or NULL when all are fine.
   *
   * A text that was there stays, in any language: a translation starts with
   * the texts of the original. So does one the site gives: the default value
   * of its field, and what an undo or a copy brought (StoredValues).
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   What is saved.
   * @param \Drupal\Core\Entity\FieldableEntityInterface|null $original
   *   What the save starts from; NULL for a new entity.
   */
  public static function problem(FieldableEntityInterface $entity, ?FieldableEntityInterface $original): ?string {
    if (!\Drupal::hasContainer() || !\Drupal::entityTypeManager()->hasDefinition('filter_format')) {
      return NULL;
    }
    foreach (EntityLanguages::of($entity) as $version) {
      foreach ($version->getFields(FALSE) as $name => $items) {
        $property = self::formatProperty($items->getFieldDefinition()->getFieldStorageDefinition()->getPropertyDefinitions());
        if ($property === NULL) {
          continue;
        }
        $had = NULL;
        foreach ($items as $item) {
          $format = (string) ($item->getValue()[$property] ?? '');
          if ($format === '' || !self::refused($format)) {
            continue;
          }
          $had ??= array_merge(
            self::texts($original, (string) $name),
            self::texts(StoredValues::of($entity), (string) $name),
            array_map(self::text(...), array_filter((array) $items->getFieldDefinition()->getDefaultValue($version), 'is_array')),
          );
          if (!in_array(self::text($item->getValue()), $had, TRUE)) {
            return sprintf("%s: this user may not use the text format '%s', so a text in it stays as it was.", $name, $format);
          }
        }
      }
    }
    return NULL;
  }

  /**
   * Whether a violation is about a format that problem() decides.
   *
   * Drupal's validation refuses a text in a format its user may not use,
   * also one that was there. Its forms leave that violation out.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   What was validated.
   * @param string $path
   *   The violation's property path, "body.0.format".
   */
  public static function decides(FieldableEntityInterface $entity, string $path): bool {
    $parts = explode('.', $path);
    if (count($parts) !== 3 || !ctype_digit($parts[1]) || !$entity->hasField($parts[0])) {
      return FALSE;
    }
    $items = $entity->get($parts[0]);
    if (self::formatProperty($items->getFieldDefinition()->getFieldStorageDefinition()->getPropertyDefinitions()) !== $parts[2]) {
      return FALSE;
    }
    $format = (string) ($items->get((int) $parts[1])?->getValue()[$parts[2]] ?? '');
    return $format !== '' && self::refused($format);
  }

  /**
   * Whether the site has the format and the current user may not use it.
   *
   * One the site does not have is for Drupal's validation; a text in it is
   * shown as nothing.
   */
  public static function refused(string $format): bool {
    $loaded = \Drupal::entityTypeManager()->getStorage('filter_format')->load($format);
    return $loaded !== NULL && !$loaded->access('use');
  }

  /**
   * The property that holds the format, for a field that has one.
   *
   * @param \Drupal\Core\TypedData\DataDefinitionInterface[] $properties
   *   The field's properties.
   */
  private static function formatProperty(array $properties): ?string {
    foreach ($properties as $name => $definition) {
      if ($definition->getDataType() === 'filter_format') {
        return (string) $name;
      }
    }
    return NULL;
  }

  /**
   * The texts a field had, in every language.
   *
   * @return array<int, array<string, string>>
   *   Each text with its format, as text() gives it.
   */
  private static function texts(?FieldableEntityInterface $original, string $name): array {
    $texts = [];
    foreach ($original === NULL ? [] : EntityLanguages::of($original) as $version) {
      foreach ($version->hasField($name) ? $version->get($name) : [] as $item) {
        $texts[] = self::text($item->getValue());
      }
    }
    return $texts;
  }

  /**
   * One text with its format, to compare: no summary is an empty one.
   *
   * @param array<string, mixed> $values
   *   The values of one item.
   *
   * @return array<string, string>
   *   The filled values by property, in one order.
   */
  private static function text(array $values): array {
    $values = array_filter(array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $values), static fn(string $v): bool => $v !== '');
    ksort($values);
    return $values;
  }

}
