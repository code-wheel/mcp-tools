<?php

declare(strict_types=1);

namespace Drupal\tool_check_test\Plugin\tool\Tool;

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
 * One fault of each other rule: names-missing-tool, shapeless-list, bare-input, unlisted-choice.
 */
#[Tool(
  id: 'tool_check_test_faulty',
  label: new TranslatableMarkup('Faulty'),
  description: new TranslatableMarkup('Lists things. Use mcp_no_such_tool to make one first.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'items' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Items'),
      description: new TranslatableMarkup('The things.'),
      required: FALSE,
    ),
    'note' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Note'),
      description: new TranslatableMarkup('Note'),
      required: FALSE,
    ),
    'status' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Status'),
      description: new TranslatableMarkup('Only things in this state.'),
      required: FALSE,
    ),
  ],
)]
final class Faulty extends ToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    return ExecutableResult::success(new TranslatableMarkup('OK'));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
