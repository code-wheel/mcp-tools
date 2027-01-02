<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Plugin\tool\Tool;

use Drupal\mcp_tools\Trait\WriteAccessTrait;
use Drupal\mcp_tools_recipes\Service\AccessGuard;
use Drupal\mcp_tools_recipes\Service\AccessQuestion;
use Drupal\mcp_tools_recipes\Service\RecipesService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\JsonText;
use Drupal\mcp_tools\Service\SecretRedactor;
use Drupal\mcp_tools\Tool\AlwaysAsksForSomeInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_recipes_apply',
  label: new TranslatableMarkup('Apply Recipe'),
  description: new TranslatableMarkup('Apply a Drupal Recipe to configure the site. WARNING: This can make significant changes. Requires admin scope.'),
  operation: ToolOperation::Trigger,
  input_definitions: [
    'recipe_name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Recipe Name'),
      description: new TranslatableMarkup('The machine name (directory name) of the recipe to apply.'),
      required: TRUE,
    ),
    'inputs' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Inputs'),
      description: new TranslatableMarkup('Values for the recipe\'s inputs, by name, e.g. {"site_name": "My site"}. An input not given gets its default. mcp_recipes_get shows a recipe\'s inputs.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'recipe' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Recipe Name'),
      description: new TranslatableMarkup('Name of the applied recipe.'),
    ),
    'path' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Recipe Path'),
      description: new TranslatableMarkup('Filesystem path to the recipe.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Status message about the operation.'),
    ),
  ],
)]
class ApplyRecipe extends McpToolsToolBase implements AlwaysAsksForSomeInterface {

  protected const MCP_CATEGORY = 'recipes';

  /**
   * The recipe that was not there when this call was checked, if so.
   */
  private ?string $missing = NULL;

  /**
   * How many names the question gives of what changes no access.
   */
  private const NAMES = 30;


  use WriteAccessTrait;

  /**
   * The recipes service.
   */
  protected RecipesService $recipesService;

  /**
   * Whether a person is asked before a recipe is applied.
   *
   * NULL between an update of the code and the cache rebuild: then, yes.
   */
  protected ?AccessQuestion $accessQuestion;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->recipesService = $container->get('mcp_tools_recipes.recipes');
    $instance->accessQuestion = $container->get('mcp_tools_recipes.access_question', ContainerInterface::NULL_ON_INVALID_REFERENCE);
    $instance->accessManager = $container->get('mcp_tools.access_manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    // Require admin scope for this operation.
    $accessDenied = $this->checkAdminAccess();
    if ($accessDenied) {
      return $accessDenied;
    }

    $recipeName = $input['recipe_name'] ?? '';

    if (empty($recipeName)) {
      return [
        'success' => FALSE,
        'error' => 'Recipe name is required.',
      ];
    }

    // No such recipe when this call was checked, so nobody was asked. One
    // that another call wrote since then does not run on that.
    if ($this->missing !== NULL && $this->missing === self::nameIn($input)) {
      $found = $this->recipesService->validateRecipe($this->missing);
      return !$found['success'] ? $found : [
        'success' => FALSE,
        'error' => sprintf('There was no recipe "%s" when this call was checked, and there is one now. Nobody was asked about it, so nothing was applied. Call the tool again.', $this->missing),
      ];
    }

    $apply = fn(): array => $this->recipesService->applyRecipe($recipeName, (array) ($input['inputs'] ?? []));
    // Nothing in this recipe says that it changes access, so the question
    // did not say it either: it is held to that while it runs.
    return $this->accessQuestion?->isOn() !== FALSE && !$this->recipesService->changesAccess($recipeName) ? AccessGuard::during($apply) : $apply();
  }

  /**
   * The recipe's name as the call will have it: a number becomes text.
   */
  private static function nameIn(array $arguments): string {
    $name = $arguments['recipe_name'] ?? '';
    return is_scalar($name) ? (string) $name : '';
  }

  /**
   * {@inheritdoc}
   *
   * Every recipe, whoever wrote it, unless a person switched that off for
   * the site. What the recipe does is not weighed here: a recipe can change
   * anything, and a reading of it can miss something.
   */
  public function alwaysAsks(array $arguments): bool {
    $recipeName = self::nameIn($arguments);
    if ($recipeName === '' || $this->accessQuestion?->isOn() === FALSE) {
      return FALSE;
    }
    $there = $this->recipesService->has($recipeName);
    $this->missing = $there ? NULL : $recipeName;
    return $there;
  }

  /**
   * {@inheritdoc}
   */
  public function reasonToAsk(array $arguments): ?string {
    $recipeName = self::nameIn($arguments);
    $always = $this->alwaysAsks($arguments);
    try {
      $unreviewed = $recipeName === '' ? [] : $this->recipesService->unreviewedIn($recipeName);
      return $always || $unreviewed !== [] ? $this->describe($recipeName, $unreviewed, $always, (array) ($arguments['inputs'] ?? [])) : NULL;
    }
    catch (\Throwable $e) {
      // A recipe that cannot be described is asked about all the same.
      return sprintf('The recipe "%s" would be applied. What it does could not be read (%s).', $recipeName, $e->getMessage());
    }
  }

  /**
   * What the person is told: what changes access first, and in full.
   */
  private function describe(string $recipeName, array $unreviewed, bool $always, array $inputs): string {
    $reason = sprintf('The recipe "%s" would be applied.', $recipeName);
    if ($unreviewed !== []) {
      $reason .= sprintf(' It was written through MCP and no person has reviewed it (%s). A recipe can change any config and grant any permission.', implode(', ', $unreviewed));
    }
    if (!$always) {
      $installs = array_unique($this->recipesService->installsIn($recipeName));
      return $reason . ($installs === [] ? '' : ' It installs: ' . implode(', ', $installs) . '.');
    }
    $access = $this->recipesService->accessChangesIn($recipeName);
    if ($access['changes'] !== []) {
      $reason .= ' It changes who may do what on this site: ' . implode('; ', $access['changes']) . '.';
    }
    if ($access['installs'] !== []) {
      $reason .= ' It installs: ' . implode(', ', $access['installs']) . '. The install code of a module can change roles too.';
    }
    // The rest of the list: on the site already, a theme, or all of it when
    // the recipe could not be read.
    $listed = $unreviewed === [] ? [] : array_diff(array_unique($this->recipesService->installsIn($recipeName)), $access['installs']);
    if ($listed !== []) {
      $reason .= sprintf(' Its install list %s: %s.', $access['installs'] === [] ? 'names' : 'also names', implode(', ', $listed));
    }
    if ($access['changes'] === [] && $access['installs'] === []) {
      $reason .= ' Its files show no change to who may do what on this site, and no new module.';
    }
    if ($access['others'] !== []) {
      $more = count($access['others']) - self::NAMES;
      $reason .= ($access['changes'] === [] ? ' It writes: ' : ' It also writes: ') . implode(', ', array_slice($access['others'], 0, self::NAMES)) . ($more > 0 ? sprintf(' and %d more', $more) : '') . '.';
    }
    if ($inputs !== []) {
      $reason .= ' Its inputs: ' . JsonText::of(SecretRedactor::redact($inputs), JSON_UNESCAPED_UNICODE) . '.';
    }
    return $reason;
  }

}
