<?php

declare(strict_types=1);

namespace Drupal\foreign_tool_test\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Exception\RequirementsException;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;

/**
 * A tool that says it cannot work until the site has a key for it.
 */
#[Tool(
  id: 'foreign_test_needs_key',
  label: new TranslatableMarkup('Foreign needs a key'),
  description: new TranslatableMarkup('Reads from a service that needs a key.'),
  operation: ToolOperation::Read,
  permission: 'access site reports',
)]
final class ForeignNeedsKey extends ToolBase {

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): void {
    if (!\Drupal::state()->get('foreign_tool_test.key')) {
      throw new RequirementsException('The key of the foreign service is not set.');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    return ExecutableResult::success(new TranslatableMarkup('Read with the key.'));
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
