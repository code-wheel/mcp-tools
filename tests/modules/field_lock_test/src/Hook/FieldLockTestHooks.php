<?php

declare(strict_types=1);

namespace Drupal\field_lock_test\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;

/**
 * Locks fields against editing, as Field Permissions would.
 *
 * The state value field_lock_test.locked holds field names and field
 * types: a field with either is not editable, by anyone. The state value
 * field_lock_test.hidden holds names of fields nobody may view, and
 * field_lock_test.hidden_on, by field name, the IDs of the items where
 * nobody may: asked without an item, such a field is not refused.
 */
final class FieldLockTestHooks {

  /**
   * Implements hook_entity_field_access().
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $locked = (array) \Drupal::state()->get('field_lock_test.locked', []);
    $hit = in_array($field_definition->getName(), $locked, TRUE) || in_array($field_definition->getType(), $locked, TRUE);
    $hidden = in_array($field_definition->getName(), (array) \Drupal::state()->get('field_lock_test.hidden', []), TRUE);
    $on = (array) (((array) \Drupal::state()->get('field_lock_test.hidden_on', []))[$field_definition->getName()] ?? []);
    $hidden = $hidden || ($items !== NULL && in_array((int) $items->getEntity()->id(), $on, TRUE));
    return AccessResult::forbiddenIf(($operation === 'edit' && $hit) || ($operation === 'view' && $hidden))->setCacheMaxAge(0);
  }

}
