<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_theme\Plugin\tool\Tool;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\mcp_tools_theme\Service\ThemeService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_theme_disable',
  label: new TranslatableMarkup('Disable Theme'),
  description: new TranslatableMarkup('Disable/uninstall a theme. Cannot disable the default or admin theme. Its settings and the blocks placed in it are deleted with it: mcp_theme_enable turns the theme on again but does not bring them back.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  input_definitions: [
    'theme' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Theme'),
      description: new TranslatableMarkup('Machine name of the theme to disable'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'theme' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Theme'),
      description: new TranslatableMarkup('Machine name of the theme that was disabled. Use mcp_theme_enable to re-enable if needed.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Theme Label'),
      description: new TranslatableMarkup('Human-readable name of the disabled theme.'),
    ),
    'also_deleted' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Also deleted'),
      description: new TranslatableMarkup('Names of the config Drupal deleted because it depended on the theme: the blocks placed in it. Empty where nothing went.'),
    ),
    'config_changed' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Config changed'),
      description: new TranslatableMarkup('Names of config Drupal changed so that it goes on without the theme. Empty where nothing changed.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Human-readable confirmation or error message.'),
    ),
    'changed' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Changed'),
      description: new TranslatableMarkup('TRUE if the theme was disabled, FALSE if it was already disabled or is the default/admin theme.'),
    ),
  ],
)]
class DisableTheme extends McpToolsToolBase implements AsksFirstInterface {

  /**
   * Why this call needs a yes from a person, if it does.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   *
   * @return string|null
   *   What goes with the theme, or NULL where nothing does.
   */
  public function reasonToAsk(array $arguments): ?string {
    $theme = $arguments['theme'] ?? NULL;
    // A user who may not change themes is refused by the call itself, and
    // is told nothing of the theme's blocks first.
    if (!is_string($theme) || $theme === '' || !$this->themeHandler->themeExists($theme)
      || EntityAccess::permissionDenied('administer themes', 'change the site\'s themes') !== NULL) {
      return NULL;
    }
    // The default and the admin theme are not uninstalled: the call says
    // so itself, and nobody is asked about what will not happen.
    $system = $this->configFactory->get('system.theme');
    if (in_array($theme, [$system->get('default'), $system->get('admin')], TRUE)) {
      return NULL;
    }
    $words = ConfigDependents::words(ConfigDependents::ofExtension('theme', $theme), FALSE);
    return $words === '' ? NULL : "This uninstalls the theme '$theme'. $words";
  }

  protected const MCP_CATEGORY = 'theme';


  /**
   * The theme service.
   *
   * @var \Drupal\mcp_tools_theme\Service\ThemeService
   */
  protected ThemeService $themeService;

  /**
   * The theme handler.
   */
  protected ThemeHandlerInterface $themeHandler;

  /**
   * The config factory.
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->themeService = $container->get('mcp_tools_theme.theme');
    $instance->themeHandler = $container->get('theme_handler');
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $theme = $input['theme'] ?? '';

    if (empty($theme)) {
      return ['success' => FALSE, 'error' => 'Theme name is required.'];
    }

    return $this->themeService->disableTheme($theme);
  }

}
