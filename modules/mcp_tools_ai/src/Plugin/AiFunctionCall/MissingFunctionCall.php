<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\Plugin\AiFunctionCall;

use Drupal\ai\Attribute\FunctionCall;
use Drupal\ai\Base\FunctionCallBase;
use Drupal\ai\Service\FunctionCalling\ExecutableFunctionCallInterface;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The answer to a model's call of a function its agent does not have.
 *
 * Not one to give an agent: MissingFunctionCallSubscriber puts it in place
 * of such a call, so the model hears that nothing ran and the run goes on.
 * Drupal AI 1.5 and 1.6 end the whole run there instead.
 */
#[FunctionCall(
  id: 'mcp_tools_missing_function',
  function_name: 'mcp_tools_missing_function',
  name: 'MCP Tools: answer to a call of a missing function',
  description: 'Not one to give an agent. When a model calls a function its agent does not have, MCP Tools answers the call with this, and the run goes on.',
  group: 'mcp_tools',
  context_definitions: [
    'function_name' => new ContextDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Function name'),
      description: new TranslatableMarkup('The name the model called.'),
      required: FALSE,
    ),
  ],
)]
final class MissingFunctionCall extends FunctionCallBase implements ExecutableFunctionCallInterface {

  /**
   * {@inheritdoc}
   *
   * @param object|null $object
   *   Unused. Drupal 12 adds it to ExecutableInterface::execute().
   */
  public function execute(?object $object = NULL): void {
    $name = (string) ($this->getContextValue('function_name') ?? '');
    $called = $name === '' ? 'such function' : "function named '$name'";
    $this->setOutput("This agent has no $called. Nothing was run. Call only a function this agent was given, by its exact name.");
  }

}
