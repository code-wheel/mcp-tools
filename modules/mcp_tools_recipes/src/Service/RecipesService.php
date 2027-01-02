<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Service;

use Drupal\Core\Recipe\RecipeRunner;
use Drupal\Core\Recipe\Recipe;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\ModulesNeverEnabled;
use Drupal\user\PermissionHandlerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Service for Drupal Recipes integration.
 *
 * Provides tools for listing, viewing, validating, and applying Drupal Recipes.
 * Drupal Recipes are YAML-based site building configurations introduced in
 * Drupal 10.3 that can be applied to configure a site.
 */
class RecipesService {

  /**
   * Minimum Drupal version for recipes support.
   */
  protected const MIN_DRUPAL_VERSION = '10.3.0';

  /**
   * State key for tracking applied recipes.
   */
  protected const APPLIED_RECIPES_STATE_KEY = 'mcp_tools_recipes.applied';

  /**
   * The note in the folder of a recipe that was written through MCP.
   *
   * A recipe changes any config, grants any permission and installs any
   * module. One that a session wrote itself carries this file until a
   * person has read the recipe and deleted it. While it is there, the
   * audit line of each apply names the recipe as unreviewed.
   */
  public const UNREVIEWED_FILE = 'UNREVIEWED.txt';

  /**
   * The permissions that Drupal marks as powerful, once they are read.
   *
   * @var string[]|null
   */
  private ?array $powerful = NULL;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ModuleExtensionList $moduleExtensionList,
    protected FileSystemInterface $fileSystem,
    protected string $appRoot,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected StateInterface $state,
    protected AccountProxyInterface $currentUser,
    protected LoggerInterface $logger,
    protected ?ThemeExtensionList $themeExtensionList = NULL,
    protected ?PermissionHandlerInterface $permissions = NULL,
  ) {}

  /**
   * Check if Drupal Recipes are supported in this Drupal version.
   *
   * @return bool
   *   TRUE if recipes are supported.
   */
  public function isRecipesSupported(): bool {
    return version_compare(\Drupal::VERSION, self::MIN_DRUPAL_VERSION, '>=');
  }

  /**
   * Get an error message for unsupported Drupal versions.
   *
   * @return array
   *   Error response array.
   */
  protected function getUnsupportedVersionError(): array {
    return [
      'success' => FALSE,
      'error' => sprintf(
        'Drupal Recipes require Drupal %s or later. Current version: %s',
        self::MIN_DRUPAL_VERSION,
        \Drupal::VERSION
      ),
      'code' => 'UNSUPPORTED_VERSION',
    ];
  }

  /**
   * List available recipes from all known recipe directories.
   *
   * @return array
   *   Result array with list of recipes.
   */
  public function listRecipes(): array {
    if (!$this->isRecipesSupported()) {
      return $this->getUnsupportedVersionError();
    }

    $recipes = [];
    $directories = $this->getRecipeDirectories();

    foreach ($directories as $source => $directory) {
      if (!is_dir($directory)) {
        continue;
      }

      $items = scandir($directory);
      foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
          continue;
        }

        $recipePath = $directory . '/' . $item;
        $recipeYml = $recipePath . '/recipe.yml';

        if (is_dir($recipePath) && file_exists($recipeYml)) {
          try {
            $recipeData = Yaml::parseFile($recipeYml);
            $recipes[] = [
              'name' => $item,
              'label' => $recipeData['name'] ?? $item,
              'description' => $recipeData['description'] ?? '',
              'type' => $recipeData['type'] ?? 'Site',
              'source' => $source,
              'path' => $recipePath,
            ];
          }
          catch (\Exception $e) {
            // Skip malformed recipes but log the issue.
            $this->logger->warning(
              'Failed to parse recipe at @path: @error',
              ['@path' => $recipeYml, '@error' => $e->getMessage()]
            );
          }
        }
      }
    }

    return [
      'success' => TRUE,
      'data' => [
        'recipes' => $recipes,
        'count' => count($recipes),
        'sources' => array_keys($directories),
      ],
    ];
  }

  /**
   * Get details of a specific recipe.
   *
   * @param string $recipeName
   *   The recipe name/directory.
   *
   * @return array
   *   Result array with recipe details.
   */
  public function getRecipe(string $recipeName): array {
    if (!$this->isRecipesSupported()) {
      return $this->getUnsupportedVersionError();
    }

    $recipePath = $this->findRecipe($recipeName);
    if (!$recipePath) {
      return [
        'success' => FALSE,
        'error' => sprintf('Recipe "%s" not found.', $recipeName),
        'code' => 'RECIPE_NOT_FOUND',
      ];
    }

    $recipeYml = $recipePath . '/recipe.yml';

    try {
      $recipeData = Yaml::parseFile($recipeYml);

      // Build comprehensive recipe information.
      $recipe = [
        'name' => $recipeName,
        'label' => $recipeData['name'] ?? $recipeName,
        'description' => $recipeData['description'] ?? '',
        'type' => $recipeData['type'] ?? 'Site',
        'path' => $recipePath,
        'install' => $recipeData['install'] ?? [],
        'config' => [],
        'recipes' => $recipeData['recipes'] ?? [],
      ];

      // Parse config imports if present.
      if (isset($recipeData['config'])) {
        $recipe['config'] = [
          'import' => $recipeData['config']['import'] ?? [],
          'actions' => $recipeData['config']['actions'] ?? [],
        ];
      }

      // Check for additional recipe files.
      $recipe['files'] = $this->getRecipeFiles($recipePath);

      return [
        'success' => TRUE,
        'data' => $recipe,
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => sprintf('Failed to read recipe "%s": %s', $recipeName, $e->getMessage()),
        'code' => 'RECIPE_READ_ERROR',
      ];
    }
  }

  /**
   * Validate a recipe before applying.
   *
   * @param string $recipeName
   *   The recipe name/directory.
   *
   * @return array
   *   Result array with validation results.
   */
  public function validateRecipe(string $recipeName): array {
    if (!$this->isRecipesSupported()) {
      return $this->getUnsupportedVersionError();
    }

    $recipePath = $this->findRecipe($recipeName);
    if (!$recipePath) {
      return [
        'success' => FALSE,
        'error' => sprintf('Recipe "%s" not found.', $recipeName),
        'code' => 'RECIPE_NOT_FOUND',
      ];
    }

    $recipeYml = $recipePath . '/recipe.yml';
    $errors = [];
    $warnings = [];

    try {
      $recipeData = Yaml::parseFile($recipeYml);

      // Check required fields.
      if (empty($recipeData['name'])) {
        $errors[] = 'Recipe is missing required "name" field.';
      }

      // Every install entry was checked as a module, so a core recipe that
      // installs a theme failed. A theme counts now.
      $themes = $this->themeExtensionList;
      foreach ((array) ($recipeData['install'] ?? []) as $extension) {
        if ($this->moduleExtensionList->exists($extension)) {
          if (!$this->moduleExtensionList->get($extension)->status) {
            $warnings[] = sprintf('Module "%s" is not currently enabled but will be installed.', $extension);
          }
        }
        elseif ($themes === NULL || !$themes->exists($extension)) {
          $errors[] = sprintf('Required module "%s" is not available.', $extension);
        }
      }
      // A module never enabled through MCP, in this recipe or one it
      // includes: a recipe is not a way around that list.
      foreach ($this->modulesNeverEnabledIn($recipePath) as $module => $why) {
        $errors[] = sprintf('The recipe installs "%s", which is not enabled through MCP: %s.', $module, $why);
      }
      // Then Drupal's own checks, the ones it runs before it applies a
      // recipe: the file's constraints, the recipes it needs, config actions.
      // They need a site; a service the site built has the theme list.
      if ($errors === [] && $this->themeExtensionList !== NULL) {
        try {
          Recipe::createFromDirectory($recipePath);
        }
        catch (\Throwable $e) {
          $errors[] = $e->getMessage();
        }
      }

      // Validate recipe dependencies.
      if (!empty($recipeData['recipes'])) {
        foreach ($recipeData['recipes'] as $dependency) {
          if (!is_string($dependency) || !$this->includedRecipe($recipePath, $dependency)) {
            $errors[] = sprintf('Dependent recipe "%s" not found.', is_scalar($dependency) ? $dependency : gettype($dependency));
          }
        }
      }

      // Validate config directory.
      $configDir = $recipePath . '/config';
      if (is_dir($configDir)) {
        $configFiles = glob($configDir . '/*.yml');
        foreach ($configFiles as $configFile) {
          try {
            Yaml::parseFile($configFile);
          }
          catch (\Exception $e) {
            $errors[] = sprintf(
              'Invalid YAML in config file "%s": %s',
              basename($configFile),
              $e->getMessage()
            );
          }
        }
      }

      // Check if RecipeRunner class exists.
      if (!class_exists('Drupal\Core\Recipe\RecipeRunner')) {
        $warnings[] = 'RecipeRunner class not found. Recipe may need to be applied via Drush.';
      }

      $unreviewed = $this->unreviewedRecipes($recipePath);
      if ($unreviewed !== []) {
        $warnings[] = 'Written through MCP and not reviewed by a person yet: ' . implode(', ', $unreviewed) . '. The audit log says so when it is applied.';
      }

      $isValid = empty($errors);

      return [
        'success' => TRUE,
        'data' => [
          'recipe' => $recipeName,
          'valid' => $isValid,
          'errors' => $errors,
          'warnings' => $warnings,
          'message' => $isValid
            ? 'Recipe validation passed.'
            : 'Recipe validation failed with errors.',
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => sprintf('Failed to validate recipe "%s": %s', $recipeName, $e->getMessage()),
        'code' => 'VALIDATION_ERROR',
      ];
    }
  }

  /**
   * Apply a recipe to the site.
   *
   * @param string $recipeName
   *   The recipe name/directory.
   * @param array $inputs
   *   Values for the recipe's inputs, by name; others get their default.
   *
   * @return array
   *   Result array indicating success or failure.
   */
  public function applyRecipe(string $recipeName, array $inputs = []): array {
    if (!$this->isRecipesSupported()) {
      return $this->getUnsupportedVersionError();
    }

    // Require admin scope for applying recipes.
    if (!$this->accessManager->canAdmin()) {
      return [
        'success' => FALSE,
        'error' => 'Applying recipes requires admin scope. This operation can make significant changes to your site.',
        'code' => 'INSUFFICIENT_SCOPE',
      ];
    }
    // Drupal's own permission for it (EntityAccess): a recipe installs
    // modules and changes config, as the Extend page does.
    if (($denied = EntityAccess::permissionDenied('administer modules', 'apply a recipe, which can install modules and change any setting')) !== NULL) {
      return $denied;
    }

    // A recipe may bring content, itself or in a recipe it includes, and
    // its config actions may change any setting, config-only mode among
    // them. So config-only mode refuses every recipe while content is not
    // allowed, not only those with content.
    if (!$this->accessManager->isWriteKindAllowed(AccessManager::WRITE_KIND_CONTENT)) {
      $this->auditLogger->logFailure('apply_recipe', 'recipe', $recipeName, ['error' => 'config-only mode']);
      return [
        'success' => FALSE,
        'error' => sprintf('Recipe "%s" is refused in config-only mode: a recipe can bring content and change any setting, this mode among them. Nothing was applied.', $recipeName),
        'code' => 'ACCESS_DENIED',
      ];
    }

    // Validate first.
    $validation = $this->validateRecipe($recipeName);
    if (!$validation['success']) {
      return $validation;
    }

    if (!$validation['data']['valid']) {
      return [
        'success' => FALSE,
        'error' => 'Recipe validation failed. Fix errors before applying.',
        'errors' => $validation['data']['errors'],
        'code' => 'VALIDATION_FAILED',
      ];
    }

    $recipePath = $this->findRecipe($recipeName);

    // A recipe that was written through MCP and that no person has read
    // yet is run all the same: the admin scope is the gate. The audit line
    // names it, whether the run works or not.
    $unreviewed = $this->unreviewedRecipes((string) $recipePath);
    $trail = $unreviewed === [] ? [] : ['unreviewed' => $unreviewed];

    // Check if RecipeRunner is available.
    if (!class_exists('Drupal\Core\Recipe\RecipeRunner')) {
      $this->auditLogger->logFailure('apply_recipe', 'recipe', $recipeName, [
        'error' => 'RecipeRunner class not available',
      ]);

      return [
        'success' => FALSE,
        'error' => 'RecipeRunner class not available. Please apply this recipe using Drush: drush recipe ' . $recipePath,
        'code' => 'RUNNER_NOT_AVAILABLE',
        'drush_command' => 'drush recipe ' . $recipePath,
      ];
    }

    // This line is written before the recipe runs. A recipe changes any
    // config, the settings of MCP Tools among it: one that switched the
    // audit log off would leave no line of its own run.
    // An unreviewed recipe makes both of its lines ones a person should
    // look at.
    $log = $trail === [] ? 'logSuccess' : 'logSensitive';
    $this->auditLogger->$log('apply_recipe_start', 'recipe', $recipeName, [
      'path' => $recipePath,
    ] + $trail);
    $auditWasOn = $this->auditIsOn();

    try {
      // Load and apply the recipe using Drupal's RecipeRunner.
      $recipe = Recipe::createFromDirectory($recipePath);
      // The recipe's inputs, from the call or their defaults. Without this
      // Drupal had none, and ${name} placeholders were stored as written.
      if (isset($recipe->input) && method_exists($recipe->input, 'collectAll')) {
        $collector = new ToolInputCollector($inputs);
        $recipe->input->collectAll($collector);
        if (($unused = $collector->unused()) !== []) {
          return [
            'success' => FALSE,
            'error' => sprintf('Recipe "%s" has no input %s. Its inputs: %s. Nothing was applied.', $recipeName, implode(', ', $unused), implode(', ', $collector->asked) ?: 'none'),
          ];
        }
      }
      RecipeRunner::processRecipe($recipe);

      // Track applied recipe.
      $this->trackAppliedRecipe($recipeName, $recipePath);

      $this->auditLogger->$log('apply_recipe', 'recipe', $recipeName, [
        'path' => $recipePath,
      ] + $trail);

      $note = $unreviewed === [] ? '' : ' It was written through MCP and no person had reviewed it (' . implode(', ', $unreviewed) . '). The audit log says so.';
      $note .= $this->noteAuditSwitchedOff($auditWasOn, $recipeName);

      return [
        'success' => TRUE,
        'data' => [
          'recipe' => $recipeName,
          'path' => $recipePath,
          'message' => sprintf('Recipe "%s" applied successfully.', $recipeName) . $note,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('apply_recipe', 'recipe', $recipeName, [
        'error' => $e->getMessage(),
      ] + $trail);

      return [
        'success' => FALSE,
        'error' => sprintf('Failed to apply recipe "%s": %s', $recipeName, $e->getMessage()) . $this->noteAuditSwitchedOff($auditWasOn, $recipeName),
        'code' => 'APPLY_ERROR',
      ];
    }
  }

  /**
   * The unreviewed recipes a recipe would run: itself, or ones it pulls in.
   *
   * @param string $recipeName
   *   The recipe's machine name.
   *
   * @return string[]
   *   Their names. Empty for a recipe that is not there.
   */
  public function unreviewedIn(string $recipeName): array {
    return $this->unreviewedRecipes((string) $this->findRecipe($recipeName));
  }

  /**
   * Whether there is such a recipe, found as applyRecipe() finds it.
   */
  public function has(string $recipeName): bool {
    return $this->isRecipesSupported() && $this->findRecipe($recipeName) !== NULL;
  }

  /**
   * What a recipe would change about who may do what (RecipeAccess).
   *
   * @param string $recipeName
   *   The recipe's machine name.
   *
   * @return array<string, string[]>
   *   Under "changes" each in a few words, under "installs" the modules and
   *   under "others" the names of what else it writes. All empty for a recipe
   *   that is not there. One that cannot be read counts
   *   as a change: nobody can say that it makes none.
   */
  public function accessChangesIn(string $recipeName): array {
    $path = $this->isRecipesSupported() ? $this->findRecipe($recipeName) : NULL;
    if ($path === NULL) {
      return ['changes' => [], 'installs' => [], 'others' => []];
    }
    try {
      $recipe = Recipe::createFromDirectory($path);
      return [
        'changes' => RecipeAccess::changes($recipe, $this->powerfulPermissions()),
        'installs' => RecipeAccess::installs($recipe),
        'others' => RecipeAccess::others($recipe),
      ];
    }
    catch (\Throwable $e) {
      $unread = 'what it does could not be read (' . $e->getMessage() . ')';
      return ['changes' => [$unread], 'installs' => [], 'others' => []];
    }
  }

  /**
   * The permissions that Drupal marks as powerful.
   *
   * @return string[]
   *   Their names.
   */
  private function powerfulPermissions(): array {
    return $this->powerful ??= array_keys(array_filter($this->permissions?->getPermissions() ?? [], static fn(array $permission): bool => !empty($permission['restrict access'])));
  }

  /**
   * Whether a recipe changes access, or could by a module it installs.
   */
  public function changesAccess(string $recipeName): bool {
    $access = $this->accessChangesIn($recipeName);
    return $access['changes'] !== [] || $access['installs'] !== [];
  }

  /**
   * The recipes that were applied through MCP and that nobody has reviewed.
   *
   * For the status report: a recipe is named until a person has deleted
   * the note in its folder.
   *
   * @return string[]
   *   The names of the applied recipes that run an unreviewed one.
   */
  public function appliedUnreviewed(): array {
    $names = [];
    foreach ((array) $this->state->get(self::APPLIED_RECIPES_STATE_KEY, []) as $name => $applied) {
      if ($this->unreviewedRecipes((string) ($applied['path'] ?? '')) !== []) {
        $names[] = (string) $name;
      }
    }
    return $names;
  }

  /**
   * Whether MCP Tools writes its audit lines, as the audit logger reads it.
   */
  protected function auditIsOn(): bool {
    return (bool) ($this->configFactory->get('mcp_tools.settings')->get('access.audit_logging') ?? TRUE);
  }

  /**
   * Says so when a recipe switched the audit log off.
   *
   * The warning goes to the site's log by this module's own channel, which
   * the setting does not silence.
   *
   * @param bool $wasOn
   *   Whether the audit log was on before the recipe ran.
   * @param string $recipeName
   *   The recipe that ran.
   *
   * @return string
   *   A sentence for the answer, or nothing.
   */
  protected function noteAuditSwitchedOff(bool $wasOn, string $recipeName): string {
    if (!$wasOn || $this->auditIsOn()) {
      return '';
    }
    $this->logger->warning('The recipe "@recipe", applied through MCP, switched the audit log of MCP Tools off (access.audit_logging).', ['@recipe' => $recipeName]);
    return ' It switched the audit log of MCP Tools off.';
  }

  /**
   * Get list of recipes that have been applied.
   *
   * @return array
   *   Result array with list of applied recipes.
   */
  public function getAppliedRecipes(): array {
    if (!$this->isRecipesSupported()) {
      return $this->getUnsupportedVersionError();
    }

    // Kept by name. The answer is a list: a map goes out as a JSON object,
    // and the output schema says array.
    $appliedRecipes = array_values((array) $this->state->get(self::APPLIED_RECIPES_STATE_KEY, []));

    return [
      'success' => TRUE,
      'data' => [
        'recipes' => $appliedRecipes,
        'count' => count($appliedRecipes),
      ],
    ];
  }

  /**
   * Create a new recipe file.
   *
   * @param string $name
   *   The recipe machine name (directory name).
   * @param string $description
   *   Human-readable description.
   * @param array $config
   *   Recipe configuration including modules, config, etc.
   *
   * @return array
   *   Result array indicating success or failure.
   */
  public function createRecipe(string $name, string $description, array $config = []): array {
    if (!$this->isRecipesSupported()) {
      return $this->getUnsupportedVersionError();
    }

    // Require admin scope for creating recipes.
    if (!$this->accessManager->canAdmin()) {
      return [
        'success' => FALSE,
        'error' => 'Creating recipes requires admin scope.',
        'code' => 'INSUFFICIENT_SCOPE',
      ];
    }
    // Drupal's own permission for it (EntityAccess): a recipe installs
    // modules and changes config, as the Extend page does.
    if (($denied = EntityAccess::permissionDenied('administer site configuration', 'write a recipe')) !== NULL) {
      return $denied;
    }

    // A module never enabled through MCP, named here or in a recipe this
    // one includes: not written, so not applied either.
    $never = [];
    foreach ((array) ($config['install'] ?? []) as $module) {
      if (is_string($module) && ($why = ModulesNeverEnabled::why($module)) !== NULL) {
        $never[$module] = $why;
      }
    }
    foreach ((array) ($config['recipes'] ?? []) as $included) {
      if (is_string($included) && ($path = $this->includedRecipe($this->appRoot . '/recipes/' . basename($name), $included))) {
        $never += $this->modulesNeverEnabledIn($path);
      }
    }
    if ($never !== []) {
      $module = array_key_first($never);
      return [
        'success' => FALSE,
        'error' => sprintf('The recipe would install "%s", which is not enabled through MCP: %s. Nothing was written.', $module, $never[$module]),
        'code' => 'VALIDATION_ERROR',
      ];
    }

    // Validate recipe name (machine name format).
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
      return [
        'success' => FALSE,
        'error' => 'Recipe name must be a valid machine name (lowercase letters, numbers, underscores, starting with a letter).',
        'code' => 'INVALID_NAME',
      ];
    }

    // Create in the site's recipes directory.
    $recipesDir = $this->appRoot . '/recipes';
    $recipePath = $recipesDir . '/' . $name;

    // Check if recipe already exists.
    if (is_dir($recipePath)) {
      return [
        'success' => FALSE,
        'error' => sprintf('Recipe "%s" already exists at %s', $name, $recipePath),
        'code' => 'RECIPE_EXISTS',
      ];
    }

    try {
      // Create recipe directory.
      if (!is_dir($recipesDir)) {
        $this->fileSystem->mkdir($recipesDir, 0755, TRUE);
      }
      $this->fileSystem->mkdir($recipePath, 0755, TRUE);

      // Build recipe.yml content.
      $recipeData = [
        'name' => $config['label'] ?? ucwords(str_replace('_', ' ', $name)),
        'description' => $description,
        'type' => $config['type'] ?? 'Site',
      ];

      // Add optional sections.
      if (!empty($config['recipes'])) {
        $recipeData['recipes'] = $config['recipes'];
      }

      if (!empty($config['install'])) {
        $recipeData['install'] = $config['install'];
      }

      if (!empty($config['config'])) {
        $recipeData['config'] = $config['config'];
      }

      // Write recipe.yml.
      $yamlContent = Yaml::dump($recipeData, 4, 2);
      file_put_contents($recipePath . '/recipe.yml', $yamlContent);
      file_put_contents(
        $recipePath . '/' . self::UNREVIEWED_FILE,
        "This recipe was written through MCP Tools (the tool mcp_recipes_create), not by a person.\n"
        . "While this file is here, the audit log says \"unreviewed\" each time MCP Tools applies the recipe.\n"
        . "Read recipe.yml and the config folder. If the recipe does what you want, delete this file.\n"
      );

      // Create config directory if config files are needed.
      if (!empty($config['config_files'])) {
        $configDir = $recipePath . '/config';
        $this->fileSystem->mkdir($configDir, 0755, TRUE);

        foreach ($config['config_files'] as $filename => $content) {
          // Validate filename to prevent path traversal.
          if (!preg_match('/^[a-zA-Z0-9_\-\.]+\.yml$/', $filename) || str_contains($filename, '..')) {
            throw new \InvalidArgumentException("Invalid config filename: {$filename}");
          }
          // A recipe of its own, in a folder without the note.
          if (strtolower($filename) === 'recipe.yml') {
            throw new \InvalidArgumentException('recipe.yml is the recipe itself, not one of its config files.');
          }
          $configContent = is_array($content) ? Yaml::dump($content, 4, 2) : $content;
          file_put_contents($configDir . '/' . $filename, $configContent);
        }
      }

      $this->auditLogger->logSuccess('create_recipe', 'recipe', $name, [
        'path' => $recipePath,
        'description' => $description,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'name' => $name,
          'path' => $recipePath,
          'message' => sprintf('Recipe "%s" created successfully. It is marked as not reviewed by a person (the file %s in %s). The audit log says so when it is applied.', $name, self::UNREVIEWED_FILE, $recipePath),
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_recipe', 'recipe', $name, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => sprintf('Failed to create recipe "%s": %s', $name, $e->getMessage()),
        'code' => 'CREATE_ERROR',
      ];
    }
  }

  /**
   * Get all directories where recipes may be located.
   *
   * @return array
   *   Associative array of source => path.
   */
  protected function getRecipeDirectories(): array {
    $directories = [
      'site' => $this->appRoot . '/recipes',
      'core' => $this->appRoot . '/core/recipes',
    ];

    // Add contrib module recipe directories.
    foreach ($this->moduleExtensionList->getAllInstalledInfo() as $name => $info) {
      $modulePath = $this->moduleExtensionList->getPath($name);
      $recipeDir = $this->appRoot . '/' . $modulePath . '/recipes';
      if (is_dir($recipeDir)) {
        $directories['module:' . $name] = $recipeDir;
      }
    }

    return $directories;
  }

  /**
   * Find a recipe by name in all known locations.
   *
   * @param string $recipeName
   *   The recipe name to find.
   *
   * @return string|null
   *   The recipe path or NULL if not found.
   */
  protected function findRecipe(string $recipeName): ?string {
    // Reject path traversal attempts.
    if (str_contains($recipeName, '..')) {
      return NULL;
    }

    // Check if it's an absolute path.
    if (str_starts_with($recipeName, '/')) {
      // Canonicalize the path to prevent traversal.
      $realPath = realpath($recipeName);
      if ($realPath === FALSE) {
        return NULL;
      }

      // Verify it's within an allowed recipe directory.
      $isAllowed = FALSE;
      foreach ($this->getRecipeDirectories() as $allowedDir) {
        $realAllowedDir = realpath($allowedDir);
        if ($realAllowedDir !== FALSE && str_starts_with($realPath, $realAllowedDir . '/')) {
          $isAllowed = TRUE;
          break;
        }
      }

      // Also allow paths within the Drupal root, but not its files: what is
      // uploaded is no recipe a person has read. A recipe.yml put in
      // public:// was applied by its path, with nobody asked (audit of
      // beta43).
      $drupalRoot = realpath(DRUPAL_ROOT);
      if ($drupalRoot !== FALSE && str_starts_with($realPath, $drupalRoot . '/')) {
        $isAllowed = TRUE;
      }
      foreach (['public://', 'private://', 'temporary://'] as $scheme) {
        $files = $this->fileSystem->realpath($scheme);
        $files = $files === FALSE || $files === '' ? FALSE : realpath($files);
        if ($files !== FALSE && ($realPath === $files || str_starts_with($realPath, $files . '/'))) {
          $isAllowed = FALSE;
        }
      }

      if (!$isAllowed) {
        return NULL;
      }

      if (is_dir($realPath) && file_exists($realPath . '/recipe.yml')) {
        return $realPath;
      }
      return NULL;
    }

    // Search in known directories.
    foreach ($this->getRecipeDirectories() as $directory) {
      $recipePath = $directory . '/' . $recipeName;
      if (is_dir($recipePath) && file_exists($recipePath . '/recipe.yml')) {
        return $recipePath;
      }
    }

    return NULL;
  }

  /**
   * The recipes that wait for a review: this one and the ones it pulls in.
   *
   * @param string $recipePath
   *   Path to the recipe directory.
   * @param array $seen
   *   Paths that were looked at already.
   *
   * @return string[]
   *   The folder names of the recipes that have the note.
   */
  protected function unreviewedRecipes(string $recipePath, array &$seen = []): array {
    if ($recipePath === '' || isset($seen[$recipePath])) {
      return [];
    }
    $seen[$recipePath] = TRUE;
    $found = $this->hasTheNote($recipePath) ? [basename($recipePath)] : [];
    try {
      $recipeData = Yaml::parseFile($recipePath . '/recipe.yml');
    }
    catch (\Exception $e) {
      return $found;
    }
    foreach ((array) ($recipeData['recipes'] ?? []) as $dependency) {
      if (!is_string($dependency)) {
        continue;
      }
      $path = $this->includedRecipe($recipePath, $dependency);
      if ($path) {
        $found = array_merge($found, $this->unreviewedRecipes($path, $seen));
      }
    }
    return array_values(array_unique($found));
  }

  /**
   * Whether a recipe, or a folder it is in, waits for a person's review.
   *
   * A recipe put inside another's folder had no note of its own and passed
   * as one a person had read (audit before 1.0.0).
   */
  private function hasTheNote(string $recipePath): bool {
    for ($folder = $recipePath; $folder !== $this->appRoot && $folder !== dirname($folder); $folder = dirname($folder)) {
      if (file_exists($folder . '/' . self::UNREVIEWED_FILE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Where Drupal finds a recipe that another one includes.
   *
   * As core's RecipeConfigurator::getIncludedRecipe(): a name with a slash
   * is a path from the Drupal root, any other is next to the recipe. A path
   * was looked for by its last part, not found and left out, so what it
   * installs was not seen (audit before 1.0.0).
   *
   * @return string|null
   *   The folder, or NULL when there is none.
   */
  private function includedRecipe(string $recipePath, string $name): ?string {
    $path = str_contains($name, '/') ? $this->appRoot . '/' . $name : dirname($recipePath) . '/' . $name;
    return is_file($path . '/recipe.yml') ? $path : $this->findRecipe($name);
  }

  /**
   * The extensions a recipe installs, with the recipes it includes.
   *
   * @param string $recipeName
   *   The recipe's machine name.
   *
   * @return string[]
   *   Their names. Empty for a recipe that is not there.
   */
  public function installsIn(string $recipeName): array {
    $path = (string) $this->findRecipe($recipeName);
    return $path === '' ? [] : array_values(array_unique($this->installLists($path)));
  }

  /**
   * The modules a recipe installs that are never enabled through MCP.
   *
   * @param string $recipePath
   *   Path to the recipe directory.
   *
   * @return array<string, string>
   *   Why, by module name.
   */
  protected function modulesNeverEnabledIn(string $recipePath): array {
    $never = [];
    foreach ($this->installLists($recipePath) as $extension) {
      if (($why = ModulesNeverEnabled::why($extension)) !== NULL) {
        $never[$extension] = $why;
      }
    }
    return $never;
  }

  /**
   * The install lists of a recipe and of the recipes it includes.
   *
   * Found the way Drupal finds an included recipe: includedRecipe().
   *
   * @param string $recipePath
   *   Path to the recipe directory.
   * @param array $seen
   *   Paths that were looked at already.
   *
   * @return string[]
   *   The extension names, in order, with repeats.
   */
  protected function installLists(string $recipePath, array &$seen = []): array {
    if ($recipePath === '' || isset($seen[$recipePath])) {
      return [];
    }
    $seen[$recipePath] = TRUE;
    try {
      $recipeData = Yaml::parseFile($recipePath . '/recipe.yml');
    }
    catch (\Exception $e) {
      return [];
    }
    $found = array_values(array_filter((array) ($recipeData['install'] ?? []), 'is_string'));
    foreach ((array) ($recipeData['recipes'] ?? []) as $dependency) {
      if (!is_string($dependency)) {
        continue;
      }
      $path = $this->includedRecipe($recipePath, $dependency);
      if ($path) {
        $found = array_merge($found, $this->installLists($path, $seen));
      }
    }
    return $found;
  }

  /**
   * Get list of files in a recipe directory.
   *
   * @param string $recipePath
   *   Path to the recipe directory.
   *
   * @return array
   *   List of files with their types.
   */
  protected function getRecipeFiles(string $recipePath): array {
    $files = [];

    // recipe.yml is always present.
    $files[] = ['name' => 'recipe.yml', 'type' => 'main'];

    // Check for config directory.
    $configDir = $recipePath . '/config';
    if (is_dir($configDir)) {
      $configFiles = glob($configDir . '/*.yml');
      foreach ($configFiles as $configFile) {
        $files[] = [
          'name' => 'config/' . basename($configFile),
          'type' => 'config',
        ];
      }
    }

    // Check for content directory.
    $contentDir = $recipePath . '/content';
    if (is_dir($contentDir)) {
      $contentFiles = scandir($contentDir);
      foreach ($contentFiles as $file) {
        if ($file !== '.' && $file !== '..') {
          $files[] = [
            'name' => 'content/' . $file,
            'type' => 'content',
          ];
        }
      }
    }

    return $files;
  }

  /**
   * Track an applied recipe in state.
   *
   * @param string $recipeName
   *   The recipe name.
   * @param string $recipePath
   *   The recipe path.
   */
  protected function trackAppliedRecipe(string $recipeName, string $recipePath): void {
    $appliedRecipes = $this->state->get(self::APPLIED_RECIPES_STATE_KEY, []);

    $appliedRecipes[$recipeName] = [
      'name' => $recipeName,
      'path' => $recipePath,
      'applied_at' => date('c'),
      'applied_by' => $this->currentUser->getAccountName(),
    ];

    $this->state->set(self::APPLIED_RECIPES_STATE_KEY, $appliedRecipes);
  }

}
