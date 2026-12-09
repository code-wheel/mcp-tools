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
 * A tool with none of the faults.
 */
#[Tool(
  id: 'tool_check_test_clean',
  label: new TranslatableMarkup('Clean'),
  description: new TranslatableMarkup('Lists things by tag.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'tags' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Tags'),
      description: new TranslatableMarkup('Tag names, e.g. ["news", "events"].'),
      required: FALSE,
    ),
    'status' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Status'),
      description: new TranslatableMarkup('Either "published" or "draft".'),
      required: FALSE,
    ),
  ],
)]
final class Clean extends ToolBase {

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
