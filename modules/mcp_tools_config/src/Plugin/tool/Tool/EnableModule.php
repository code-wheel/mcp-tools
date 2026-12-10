<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_config\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Tool\AlwaysAsksInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_config\Service\ModuleEnabler;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Enables a module that is already in the site's codebase.
 */
#[Tool(
  id: 'mcp_config_enable_module',
  label: new TranslatableMarkup('Enable Module'),
  description: new TranslatableMarkup("Enable a module that is already in the site's codebase, with the modules it needs. The user is asked first, on every site; a client that cannot ask is refused. It never downloads code: for a module that is not there, adding it (composer require) is the user's. An experimental module only with allow_experimental. Refused: deprecated modules, modules of tests, modules that bring tools for AI clients or open a web API, MCP Tools' own modules, and a few that run PHP or show the site's secrets. Requires admin scope."),
  operation: ToolOperation::Trigger,
  input_definitions: [
    'module' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Module'),
      description: new TranslatableMarkup('The machine name of the module, e.g. "datetime_range" or "pathauto".'),
      required: TRUE,
    ),
    'allow_experimental' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Allow experimental'),
      description: new TranslatableMarkup('Set to true to enable an experimental module, or one that needs one, when the user wants it.'),
      required: FALSE,
      default_value: FALSE,
    ),
  ],
  output_definitions: [
    'enabled' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Enabled'),
      description: new TranslatableMarkup('The modules this call enabled: the one asked for and those it needs. Empty when it was enabled already.'),
    ),
    'new_permissions' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('New permissions'),
      description: new TranslatableMarkup('Permissions of the enabled modules that no role has yet (administrator roles have them all).'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('What was enabled, or why nothing was.'),
    ),
  ],
)]
class EnableModule extends McpToolsToolBase implements AlwaysAsksInterface {

  protected const MCP_CATEGORY = 'config';

  /**
   * Config-only mode refuses it, as it refuses a recipe.
   *
   * A module's install can make content and change any setting.
   */
  protected const MCP_WRITE_KIND = AccessManager::WRITE_KIND_CONTENT;

  /**
   * What enables a module.
   */
  protected ModuleEnabler $moduleEnabler;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->moduleEnabler = $container->get('mcp_tools_config.module_enabler');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $module = trim((string) ($input['module'] ?? ''));
    if ($module === '') {
      return [
        'success' => FALSE,
        'error' => 'The machine name of the module is required, e.g. "datetime_range".',
      ];
    }
    return $this->moduleEnabler->enable($module, !empty($input['allow_experimental']));
  }

  /**
   * {@inheritdoc}
   */
  public function reasonToAsk(array $arguments): ?string {
    $module = trim((string) ($arguments['module'] ?? ''));
    if ($module === '') {
      return NULL;
    }
    $plan = $this->moduleEnabler->plan($module, !empty($arguments['allow_experimental']));
    if ($plan['refusal'] !== NULL || $plan['enable'] === []) {
      return NULL;
    }
    $others = array_values(array_diff($plan['enable'], [$module]));
    return sprintf(
      "The module '%s'%s would be enabled. That runs install code on the site and adds permissions, pages and settings, which can widen what users, and AI clients, can do. Only uninstalling undoes it, and uninstalling deletes what a module stored.",
      $module,
      $others === [] ? '' : ' and the modules it needs (' . implode(', ', $others) . ')',
    );
  }

}
