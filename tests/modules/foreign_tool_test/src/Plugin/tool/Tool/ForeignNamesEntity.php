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

/**
 * A read tool that takes an entity, as Tool Belt's field tools do.
 */
#[Tool(
  id: 'foreign_test_name_of',
  label: new TranslatableMarkup('Foreign name of'),
  description: new TranslatableMarkup('Says the label of the entity given.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity' => new InputDefinition(
      data_type: 'entity',
      label: new TranslatableMarkup('Entity'),
      description: new TranslatableMarkup('The entity to name.'),
      required: TRUE,
    ),
    'also' => new InputDefinition(
      data_type: 'entity',
      label: new TranslatableMarkup('Also'),
      description: new TranslatableMarkup('A second entity to name, if any.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The label of the entity.'),
    ),
  ],
)]
final class ForeignNamesEntity extends ToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $label = (string) $values['entity']->label();
    if (isset($values['also'])) {
      $label .= ', ' . $values['also']->label();
    }
    return ExecutableResult::success(new TranslatableMarkup('Named.'), ['label' => $label]);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
