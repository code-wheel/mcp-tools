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
 * A destructive tool whose own access check a test turns off.
 *
 * Tool API asks it before the tool runs: a refusal there comes after the
 * caller's own checks, and nothing ran.
 */
#[Tool(
  id: 'approval_test_guarded_delete',
  label: new TranslatableMarkup('Approval test: guarded delete'),
  description: new TranslatableMarkup('Says it would delete the thing named.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('What to delete.'),
      required: TRUE,
    ),
    'near' => new InputDefinition(
      data_type: 'entity',
      label: new TranslatableMarkup('Near'),
      description: new TranslatableMarkup('An entity it is near, if any.'),
      required: FALSE,
    ),
  ],
)]
final class GuardedDelete extends ToolBase {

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
    $access = AccessResult::allowedIf(!\Drupal::state()->get('approval_test_tools.forbid', FALSE));
    return $return_as_object ? $access : $access->isAllowed();
  }

}
