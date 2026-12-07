<?php

declare(strict_types=1);

namespace Drupal\approval_test_tools\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * A destructive tool that takes an entity by handle, and only says so.
 */
#[Tool(
  id: 'approval_test_delete_entity',
  label: new TranslatableMarkup('Approval test: delete an entity'),
  description: new TranslatableMarkup('Says it would delete the entity given.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'entity' => new InputDefinition(
      data_type: 'entity',
      label: new TranslatableMarkup('Entity'),
      description: new TranslatableMarkup('The entity to delete.'),
      required: TRUE,
    ),
  ],
)]
final class DeletesEntity extends ToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    \Drupal::state()->set('approval_test_tools.ran', TRUE);
    return ExecutableResult::success(new TranslatableMarkup('Would delete it.'));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
