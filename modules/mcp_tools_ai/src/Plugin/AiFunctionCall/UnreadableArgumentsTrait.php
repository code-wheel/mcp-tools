<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\Plugin\AiFunctionCall;

use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;

/**
 * Answers arguments a model sent that Drupal AI cannot read.
 *
 * Drupal AI reads the model's arguments into the function call before the
 * call runs, and throws for a value it cannot read: a word where an object
 * belongs, JSON with a brace too many or a string left open (it reads an
 * object as YAML). Nothing above catches that, so the agent's whole run
 * would end (two tasks of a small model on 2026-11-21 with the function
 * call of one tool; 2 of 72 with the gateway's run, 2026-12-08). The model
 * is told instead, as for any failed call, and nothing runs.
 */
trait UnreadableArgumentsTrait {

  /**
   * The arguments of the model that could not be read, by input name.
   *
   * The key 'arguments' with no input of that name: all of them at once.
   *
   * @var array<string, string>
   */
  protected array $unreadable = [];

  /**
   * {@inheritdoc}
   */
  public function populateValues(ToolsFunctionOutput $output) {
    $this->unreadable = [];
    try {
      parent::populateValues($output);
    }
    catch (\Throwable $e) {
      // Which ones: try each argument on its own.
      foreach ($output->getArguments() as $argument) {
        $name = $argument->getName();
        if (!array_key_exists($name, $this->getContextDefinitions())) {
          continue;
        }
        try {
          $this->setContextValue($name, $argument->getValue());
        }
        catch (\Throwable $each) {
          $this->unreadable[$name] = $each->getMessage();
        }
      }
      if ($this->unreadable === []) {
        $this->unreadable['arguments'] = $e->getMessage();
      }
    }
  }

  /**
   * What to tell the model when an argument could not be read, or NULL.
   */
  protected function unreadableMessage(): ?string {
    if ($this->unreadable === []) {
      return NULL;
    }
    $problems = [];
    foreach ($this->unreadable as $name => $problem) {
      $type = array_key_exists($name, $this->getContextDefinitions()) ? ' (' . $this->getContextDefinition($name)->getDataType() . ')' : '';
      $problems[] = '"' . $name . '"' . $type . ': ' . $problem;
    }
    return 'Nothing was run: these inputs could not be read. ' . implode(' ', $problems) . ' Send each one in the type its description names and call the tool again.';
  }

}
