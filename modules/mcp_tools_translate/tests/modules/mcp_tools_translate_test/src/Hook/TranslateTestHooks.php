<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_translate_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Test double for the paragraph duplication Layout Paragraphs performs.
 */
final class TranslateTestHooks {

  /**
   * Implements hook_entity_translation_create().
   *
   * Like layout_paragraphs_entity_translation_create(): a new translation
   * gets its own copies of the paragraphs in every translatable paragraph
   * reference field, in the language of the translation.
   */
  #[Hook('entity_translation_create')]
  public function entityTranslationCreate(FieldableEntityInterface $entity): void {
    $langcode = $entity->language()->getId();
    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      if ($definition->getType() !== 'entity_reference_revisions'
        || !$definition->isTranslatable()
        || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      $duplicates = [];
      foreach ($entity->get($name)->referencedEntities() as $paragraph) {
        $duplicate = $paragraph->createDuplicate();
        $duplicate->set('langcode', $langcode);
        $duplicates[] = $duplicate;
      }
      $entity->set($name, $duplicates);
    }
  }

  /**
   * Implements hook_entity_field_access().
   *
   * As a site that keeps one field for some users (Field Permissions and
   * the like): the field a test names in state may not be edited.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition): AccessResultInterface {
    $kept = (string) \Drupal::state()->get('mcp_tools_translate_test.no_edit', '');
    return AccessResult::forbiddenIf($operation === 'edit' && $kept !== '' && $field_definition->getName() === $kept);
  }

}
