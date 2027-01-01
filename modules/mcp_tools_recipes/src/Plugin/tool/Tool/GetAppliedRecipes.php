<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Plugin\tool\Tool;

use Drupal\mcp_tools_recipes\Service\RecipesService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_recipes_applied',
  label: new TranslatableMarkup('Get Applied Recipes'),
  description: new TranslatableMarkup('List all Drupal Recipes that have been applied to this site.'),
  operation: ToolOperation::Read,
  input_definitions: [],
  output_definitions: [
    'recipes' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Applied Recipes'),
      description: new TranslatableMarkup('List of recipes that have been applied, with name, path, applied_at timestamp, and applied_by user.'),
    ),
    'count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Recipe Count'),
      description: new TranslatableMarkup('Total number of applied recipes.'),
    ),
  ],
)]
class GetAppliedRecipes extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'recipes';

  protected const DRUPAL_PERMISSIONS = ['administer modules', 'administer site configuration'];


  /**
   * The recipes service.
   */
  protected RecipesService $recipesService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->recipesService = $container->get('mcp_tools_recipes.recipes');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    return $this->recipesService->getAppliedRecipes();
  }

}
