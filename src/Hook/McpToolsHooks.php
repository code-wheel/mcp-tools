<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\SaveRefusedException;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * The hooks of MCP Tools.
 */
final class McpToolsHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   *
   * Every argument is optional: between an update of the code and the cache
   * rebuild, Drupal makes this class as the old code had it, with none, and
   * each save on the site comes by here.
   */
  public function __construct(
    #[AutowireServiceClosure('mcp_tools.save_stamp')]
    private readonly ?\Closure $saveStamp = NULL,
    #[AutowireServiceClosure('mcp_tools.save_guard')]
    private readonly ?\Closure $saveGuard = NULL,
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
  ) {}

  /**
   * Implements hook_tool_info_alter().
   *
   * MCP Tools results set only the outputs that apply and backfill the rest
   * with NULL, and the outputSchema they advertise allows null for every
   * output. Tool API 1.0.0-beta10 and later fail a result whose required
   * outputs are unset, so every MCP Tools output is declared optional here.
   * Values that are set are still validated against their type.
   */
  #[Hook('tool_info_alter')]
  public function toolInfoAlter(array &$definitions): void {
    foreach ($definitions as $definition) {
      if (!is_object($definition) || !method_exists($definition, 'getOutputDefinitions') || !str_starts_with((string) $definition->getProvider(), 'mcp_tools')) {
        continue;
      }
      foreach ($definition->getOutputDefinitions() as $output) {
        $output->setRequired(FALSE);
      }
    }
  }

  /**
   * Implements hook_entity_presave().
   *
   * During a tool call, an entity is saved only if it passes Drupal's own
   * validation: the tools saved without it. Before that it is stamped
   * with who saves it and when, as a form's save is.
   */
  #[Hook('entity_presave')]
  public function entityPresave(EntityInterface $entity): void {
    // Every save that is not a tool's stops here, without building a
    // service.
    if (!McpToolCallContext::isRunning()) {
      return;
    }
    if ($this->saveStamp === NULL || $this->saveGuard === NULL) {
      throw new SaveRefusedException('MCP Tools was updated and the caches are not rebuilt yet, so this save cannot be checked. Nothing was saved. Run "drush cr" first.');
    }
    ($this->saveStamp)()->stamp($entity);
    ($this->saveGuard)()->check($entity);
  }

  /**
   * Implements hook_modules_uninstalled().
   *
   * A ticked module that was uninstalled came back ticked when it was
   * enabled again, though the settings page says a module enabled later is
   * not offered until it is ticked (review of beta34, 2026-11-28).
   */
  #[Hook('modules_uninstalled')]
  public function modulesUninstalled(array $modules): void {
    if ($this->configFactory === NULL) {
      return;
    }
    $config = $this->configFactory->getEditable('mcp_tools.settings');
    $chosen = $config->get('access.other_modules');
    if (!$config->isNew() && is_array($chosen) && array_intersect($chosen, $modules) !== []) {
      $config->set('access.other_modules', array_values(array_diff($chosen, $modules)))->save();
    }
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    switch ($route_name) {
      case 'help.page.mcp_tools':
        $output = '<h3>' . $this->t('About') . '</h3>';
        $output .= '<p>' . $this->t('MCP Tools provides batteries-included tools for AI assistants working with Drupal sites via the Model Context Protocol (MCP).') . '</p>';
        $output .= '<h3>' . $this->t('Tools of the base module (read only)') . '</h3>';
        $output .= '<dl>';
        $output .= '<dt>' . $this->t('Site Health') . '</dt>';
        $output .= '<dd>' . $this->t('mcp_tools_get_site_status, mcp_tools_get_system_status, mcp_tools_check_security_updates, mcp_tools_check_cron_status, mcp_tools_analyze_watchdog, mcp_tools_get_queue_status, mcp_tools_get_file_system_status') . '</dd>';
        $output .= '<dt>' . $this->t('Content') . '</dt>';
        $output .= '<dd>' . $this->t('mcp_tools_list_content_types, mcp_tools_get_recent_content, mcp_tools_search_content, mcp_tools_get_vocabularies, mcp_tools_get_terms, mcp_tools_get_files, mcp_tools_find_orphaned_files') . '</dd>';
        $output .= '<dt>' . $this->t('Configuration') . '</dt>';
        $output .= '<dd>' . $this->t('mcp_tools_get_config_status, mcp_tools_get_config, mcp_tools_list_config, mcp_list_text_formats, mcp_get_text_format') . '</dd>';
        $output .= '<dt>' . $this->t('Users') . '</dt>';
        $output .= '<dd>' . $this->t('mcp_tools_get_roles, mcp_tools_get_users, mcp_tools_get_permissions') . '</dd>';
        $output .= '<dt>' . $this->t('Structure') . '</dt>';
        $output .= '<dd>' . $this->t('mcp_tools_get_menus, mcp_tools_get_menu_tree') . '</dd>';
        $output .= '<dt>' . $this->t('Discovery') . '</dt>';
        $output .= '<dd>' . $this->t('mcp_tools_list_available') . '</dd>';
        $output .= '</dl>';
        $output .= '<h3>' . $this->t('More tools') . '</h3>';
        $output .= '<p>' . $this->t('The optional submodules add the tools that change a site, and more read tools. Enable the ones you need: content, structure, views, blocks, media and more.') . '</p>';
        return $output;
    }
    return NULL;
  }

}
