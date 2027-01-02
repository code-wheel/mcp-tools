<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Field\FieldConfigInterface;

/**
 * The config Drupal deletes or changes when a piece of config is deleted.
 *
 * Config says what it depends on. When that is deleted, Drupal deletes what
 * depended on it, or changes it where it can go on without: a block of a
 * view goes with the view, a responsive image style with the image style it
 * is made of, and a display that showed an image in a style shows the
 * original image from then on. Drupal's own delete form lists both before a
 * person says yes ("Configuration deletions", "Configuration updates").
 * A tool that deletes config asks the same here, the way that form asks.
 */
final class ConfigDependents {

  /**
   * What goes and what changes with a config entity.
   *
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $entity
   *   The config that is to be deleted.
   * @param \Drupal\Core\Config\ConfigManagerInterface|null $configManager
   *   The config manager; the site's where none is given.
   *
   * @return array{delete: list<array{name: string, label: string}>, update: list<array{name: string, label: string}>}
   *   The other config Drupal would delete, and the config it would change.
   */
  public static function of(ConfigEntityInterface $entity, ?ConfigManagerInterface $configManager = NULL): array {
    $own = $entity->getConfigDependencyName();
    $found = ['delete' => [], 'update' => []];
    $configManager ??= \Drupal::hasContainer() && \Drupal::hasService('config.manager') ? \Drupal::service('config.manager') : NULL;
    if ($configManager === NULL) {
      return $found;
    }
    // With it go the storages of fields that are on nothing else: Drupal
    // deletes a field's storage with its last field, and a view that shows
    // or filters by the field depends on the storage, not on the field.
    // Drupal's own delete form of a field asks for both names.
    $storages = self::storagesThatGo($entity);
    try {
      // A dry run, as the delete form: without it Drupal changes the very
      // objects other code loads next (a role lost its permission in the
      // cache, and the delete that followed then deleted the role).
      $changes = $configManager->getConfigEntitiesToChangeOnDependencyRemoval('config', array_merge([$own], $storages), TRUE);
    }
    catch (\Throwable) {
      return $found;
    }
    $expected = self::expected($entity);
    foreach (['delete', 'update'] as $what) {
      foreach ($changes[$what] ?? [] as $dependent) {
        $name = $dependent->getConfigDependencyName();
        foreach ($expected as $prefix) {
          if (str_starts_with($name, $prefix)) {
            continue 2;
          }
        }
        if ($name !== $own && !in_array($name, $storages, TRUE)) {
          $found[$what][] = ['name' => $name, 'label' => (string) ($dependent->label() ?? $dependent->id())];
        }
      }
    }
    return $found;
  }

  /**
   * The field storages Drupal deletes with this config.
   *
   * @return list<string>
   *   Config names of storages whose only field is this one, or is on the
   *   bundle that is deleted.
   */
  private static function storagesThatGo(ConfigEntityInterface $entity): array {
    try {
      $fields = [];
      if ($entity instanceof FieldConfigInterface) {
        $fields = [$entity];
      }
      elseif (($bundleOf = $entity->getEntityType()?->getBundleOf()) !== NULL && \Drupal::hasContainer()) {
        $fields = array_filter(
          \Drupal::service('entity_field.manager')->getFieldDefinitions($bundleOf, (string) $entity->id()),
          static fn($definition): bool => $definition instanceof FieldConfigInterface,
        );
      }
      $names = [];
      foreach ($fields as $field) {
        $storage = $field->getFieldStorageDefinition();
        if ($storage instanceof ConfigEntityInterface && count($storage->getBundles()) <= 1) {
          $names[] = $storage->getConfigDependencyName();
        }
      }
      return array_values(array_unique($names));
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * What goes and what changes with a theme or module that is uninstalled.
   *
   * The blocks placed in a theme are deleted with the theme.
   *
   * @param string $type
   *   What is uninstalled: 'theme' or 'module'.
   * @param string $name
   *   Its machine name.
   * @param \Drupal\Core\Config\ConfigManagerInterface|null $configManager
   *   The config manager; the site's where none is given.
   *
   * @return array{delete: list<array{name: string, label: string}>, update: list<array{name: string, label: string}>}
   *   The config Drupal would delete, and the config it would change.
   */
  public static function ofExtension(string $type, string $name, ?ConfigManagerInterface $configManager = NULL): array {
    $found = ['delete' => [], 'update' => []];
    $configManager ??= \Drupal::hasContainer() && \Drupal::hasService('config.manager') ? \Drupal::service('config.manager') : NULL;
    if ($configManager === NULL) {
      return $found;
    }
    try {
      $changes = $configManager->getConfigEntitiesToChangeOnDependencyRemoval($type, [$name], TRUE);
    }
    catch (\Throwable) {
      return $found;
    }
    foreach (['delete', 'update'] as $what) {
      foreach ($changes[$what] ?? [] as $dependent) {
        $found[$what][] = [
          'name' => $dependent->getConfigDependencyName(),
          'label' => (string) ($dependent->label() ?? $dependent->id()),
        ];
      }
    }
    return $found;
  }

  /**
   * The config that is part of what is deleted, by the start of its name.
   *
   * A content type's fields and displays go with the type, and a field's
   * place in the displays with the field: that is what deleting them means,
   * and naming it would bury the config a person does not expect to lose.
   *
   * @return list<string>
   *   Starts of config names.
   */
  private static function expected(ConfigEntityInterface $entity): array {
    try {
      $bundleOf = $entity->getEntityType()?->getBundleOf();
    }
    catch (\Throwable) {
      $bundleOf = NULL;
    }
    if ($bundleOf !== NULL) {
      $bundle = $entity->id();
      return [
        "field.field.$bundleOf.$bundle.",
        "field.storage.$bundleOf.",
        "core.entity_view_display.$bundleOf.$bundle.",
        "core.entity_form_display.$bundleOf.$bundle.",
        "core.base_field_override.$bundleOf.$bundle.",
        "language.content_settings.$bundleOf.$bundle",
      ];
    }
    if ($entity instanceof FieldConfigInterface) {
      $type = $entity->getTargetEntityTypeId();
      $bundle = $entity->getTargetBundle();
      return [
        "field.storage.$type." . $entity->getName(),
        "core.entity_view_display.$type.$bundle.",
        "core.entity_form_display.$type.$bundle.",
      ];
    }
    // Drupal makes two actions for every role ("add the role", "remove the
    // role") and takes them away with it.
    if ($entity->getEntityTypeId() === 'user_role') {
      return [
        'system.action.user_add_role_action.' . $entity->id(),
        'system.action.user_remove_role_action.' . $entity->id(),
      ];
    }
    return [];
  }

  /**
   * The fields of a tool's answer: the names of what went and what changed.
   *
   * @param array{delete: list<array{name: string, label: string}>, update: list<array{name: string, label: string}>} $dependents
   *   What of() found.
   *
   * @return array{also_deleted: list<string>, changed: list<string>}
   *   Config names.
   */
  public static function names(array $dependents): array {
    return [
      'also_deleted' => array_column($dependents['delete'], 'name'),
      'changed' => array_column($dependents['update'], 'name'),
    ];
  }

  /**
   * What a person is told before the delete, or NULL where nothing goes.
   *
   * For the question a tool asks first (AsksFirstInterface).
   *
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $entity
   *   The config that is to be deleted.
   * @param string|null $content
   *   What goes of the content (ContentAtStake::question()).
   */
  public static function question(ConfigEntityInterface $entity, ?string $content = NULL): ?string {
    $dependents = self::of($entity);
    if ($dependents['delete'] === [] && $dependents['update'] === [] && $content === NULL) {
      return NULL;
    }
    $said = array_filter([$content, self::words($dependents, FALSE)]);
    return sprintf("This deletes '%s' (%s). %s", (string) ($entity->label() ?? $entity->id()), $entity->getConfigDependencyName(), implode(' ', $said));
  }

  /**
   * The same as a sentence, or an empty text where nothing goes or changes.
   *
   * @param array{delete: list<array{name: string, label: string}>, update: list<array{name: string, label: string}>} $dependents
   *   What of() found.
   * @param bool $done
   *   Whether the delete has happened: "was deleted" or "would be".
   */
  public static function words(array $dependents, bool $done): string {
    $names = static fn(array $items): string => implode(', ', array_map(static fn(array $item): string => $item['name'], array_slice($items, 0, 10)))
      . (count($items) > 10 ? ', and ' . (count($items) - 10) . ' more' : '');
    $parts = [];
    if ($dependents['delete'] !== []) {
      $parts[] = sprintf('%d other piece(s) of config that depend on it %s deleted with it: %s.', count($dependents['delete']), $done ? 'were' : 'would be', $names($dependents['delete']));
    }
    if ($dependents['update'] !== []) {
      $parts[] = sprintf('%d piece(s) of config that use it %s changed to go on without it: %s.', count($dependents['update']), $done ? 'were' : 'would be', $names($dependents['update']));
    }
    return implode(' ', $parts);
  }

  /**
   * The sentence for the end of a "deleted successfully." message.
   *
   * @param array{delete: list<array{name: string, label: string}>, update: list<array{name: string, label: string}>} $dependents
   *   What of() found.
   */
  public static function after(array $dependents): string {
    $words = self::words($dependents, TRUE);
    return $words === '' ? '' : ' ' . $words;
  }

}
