<?php

declare(strict_types=1);

namespace Drupal\foreign_tool_test\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\Entity\User;

/**
 * A read tool that returns an entity, as Tool Belt's load tools do.
 */
#[Tool(
  id: 'foreign_test_load_user',
  label: new TranslatableMarkup('Foreign load user'),
  description: new TranslatableMarkup('Loads an account and returns the entity.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'uid' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('User ID'),
      description: new TranslatableMarkup('The ID of the account.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'account' => new OutputDefinition(
      data_type: 'entity',
      label: new TranslatableMarkup('Account'),
      description: new TranslatableMarkup('The account that was loaded.'),
    ),
  ],
)]
final class ForeignLoadsUser extends ToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $account = User::load((int) $values['uid']);
    if ($account === NULL) {
      return ExecutableResult::failure(new TranslatableMarkup('No such account.'));
    }
    return ExecutableResult::success(new TranslatableMarkup('Loaded.'), ['account' => $account]);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
