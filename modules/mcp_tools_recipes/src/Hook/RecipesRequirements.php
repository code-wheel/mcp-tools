<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mcp_tools_recipes\Service\AccessQuestion;
use Drupal\mcp_tools_recipes\Service\RecipesService;

/**
 * What MCP Tools Recipes adds to the status report.
 *
 * A recipe that an agent wrote was applied, and no person has read it
 * since. The audit log says so once. The status report says so until
 * someone has read the recipe and deleted the note in its folder.
 */
class RecipesRequirements {

  use StringTranslationTrait;

  public function __construct(
    private readonly RecipesService $recipes,
    private readonly ?AccessQuestion $accessQuestion = NULL,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $report = [];
    // NULL between an update of the code and the cache rebuild.
    if ($this->accessQuestion?->isOn() === FALSE) {
      $report['mcp_tools_recipes_access'] = [
        'title' => $this->t('MCP Tools: applying recipes'),
        'value' => $this->t('Nobody is asked'),
        'description' => $this->t('A person switched off the question before a recipe is applied, also one that changes roles, permissions or accounts or installs a module. It is "Ask a person before a recipe is applied" on the settings form of MCP Tools.'),
        'severity' => RequirementSeverity::Info,
      ];
    }
    $names = $this->recipes->appliedUnreviewed();
    if ($names === []) {
      return $report;
    }
    return $report + [
      'mcp_tools_recipes_unreviewed' => [
        'title' => $this->t('MCP Tools: recipes nobody has reviewed'),
        'value' => $this->formatPlural(count($names), '1 recipe', '@count recipes'),
        'description' => $this->t('Applied through MCP, written through MCP, and not reviewed by a person: @names. A recipe can change any config and grant any permission. Read recipe.yml in the folder of each one, and delete the file UNREVIEWED.txt there once you have.', ['@names' => implode(', ', $names)]),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
