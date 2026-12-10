<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_config\Service;

use Drupal\Core\DrupalKernelInterface;
use Drupal\Core\Extension\Dependency;
use Drupal\Core\Extension\ExtensionLifecycle;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\ModulesNeverEnabled;

/**
 * Enables a module that is already in the site's codebase.
 *
 * A site builder adds modules: Drupal CMS through Project Browser and its
 * recipes. Adding code stays the person's (Composer, Project Browser):
 * only a module that is there is enabled, with the modules it needs, after
 * the checks the Extend page makes: the module list read again, Drupal
 * core and PHP versions, the versions a module asks of the modules it
 * needs, and the checks before an install. Uninstalling is not offered: it
 * deletes what a module stored.
 *
 * Enabling a module rebuilds the service container. What runs after the
 * install takes its services from the new one, through the kernel; the
 * audit log keeps this call's logger, which knows the call.
 */
final class ModuleEnabler {

  public function __construct(
    private readonly ModuleExtensionList $moduleList,
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ModuleInstallerInterface $moduleInstaller,
    private readonly AccessManager $accessManager,
    private readonly AuditLogger $auditLogger,
    private readonly MessengerInterface $messenger,
    private readonly DrupalKernelInterface $kernel,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * What enabling a module would enable, or why it is refused.
   *
   * @param string $module
   *   The module's machine name.
   * @param bool $allowExperimental
   *   Whether an experimental module may be enabled.
   *
   * @return array{enable: string[], refusal: ?string}
   *   The modules to enable (the one asked for first, then those it needs
   *   that are not enabled; none when it is enabled already), or the
   *   reason it is refused.
   */
  public function plan(string $module, bool $allowExperimental = FALSE): array {
    $refuse = static fn (string $why): array => ['enable' => [], 'refusal' => $why];
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $module)) {
      return $refuse(sprintf("'%s' is not a module's machine name (lower case letters, digits and underscores, such as datetime_range).", $module));
    }
    if (($never = ModulesNeverEnabled::why($module)) !== NULL) {
      return $refuse(sprintf("The module '%s' is not enabled through MCP: %s.", $module, $never));
    }
    if ($this->moduleHandler->moduleExists($module)) {
      return ['enable' => [], 'refusal' => NULL];
    }
    // Read again, as the Extend page does: a list cached before a module
    // came, or before one gained a dependency, would plan without it while
    // the installer, which reads it again, enables it.
    $all = $this->moduleList->reset()->getList();
    if (!isset($all[$module])) {
      $offered = array_keys(array_filter($all, static fn ($extension): bool => empty($extension->info['hidden']) && !str_contains('/' . $extension->getPath() . '/', '/tests/')));
      $close = $this->closeNames($module, $offered);
      return $refuse(sprintf(
        "The module '%s' is not in this site's codebase.%s Adding code is the user's: composer require drupal/%s (or Project Browser), then enable it. A server that keeps running (STDIO) sees a module added since it started after a restart.",
        $module,
        $close === [] ? '' : ' Did you mean ' . implode(' or ', $close) . '?',
        $module,
      ));
    }

    $enable = [$module];
    foreach (array_keys($all[$module]->requires) as $dependency) {
      if (!$this->moduleHandler->moduleExists($dependency) && !in_array($dependency, $enable, TRUE)) {
        $enable[] = $dependency;
      }
    }
    $which = static fn (string $name): string => $name === $module
      ? sprintf("The module '%s'", $name)
      : sprintf("The module '%s' needs '%s', which", $module, $name);
    // The modules never enabled through MCP first, whatever else is true
    // of them.
    foreach ($enable as $name) {
      if (($never = ModulesNeverEnabled::why($name)) !== NULL) {
        return $refuse(sprintf('%s is not enabled through MCP: %s.', $which($name), $never));
      }
    }
    foreach ($enable as $name) {
      if (!isset($all[$name])) {
        return $refuse(sprintf("%s is not in this site's codebase. Adding code is the user's: composer require drupal/%s, then enable '%s'.", $which($name), $name, $module));
      }
      $extension = $all[$name];
      $info = $extension->info;
      if (($info['package'] ?? '') === 'Testing' || str_contains('/' . $extension->getPath() . '/', '/tests/')) {
        return $refuse(sprintf('%s is a module of tests, not for a site.', $which($name)));
      }
      if (!empty($info['hidden'])) {
        return $refuse(sprintf('%s is hidden: Drupal does not offer it on the Extend page, and it is not enabled through MCP.', $which($name)));
      }
      if (is_dir($this->kernel->getAppRoot() . '/' . $extension->getPath() . '/src/Plugin/tool/Tool')) {
        return $refuse(sprintf('%s brings tools for AI clients (Tool API). Which tools an agent gets is the user\'s to choose: drush mcp-tools:setup --other-modules=%s, or the MCP Tools settings page.', $which($name), $name));
      }
      if (!empty($info['core_incompatible'])) {
        return $refuse(sprintf('%s does not work with this version of Drupal (%s).', $which($name), \Drupal::VERSION));
      }
      if (isset($info['php']) && version_compare(PHP_VERSION, (string) $info['php'], '<')) {
        return $refuse(sprintf('%s needs PHP %s; this site runs %s.', $which($name), $info['php'], PHP_VERSION));
      }
      $lifecycle = $info[ExtensionLifecycle::LIFECYCLE_IDENTIFIER] ?? ExtensionLifecycle::STABLE;
      if (in_array($lifecycle, [ExtensionLifecycle::DEPRECATED, ExtensionLifecycle::OBSOLETE], TRUE)) {
        return $refuse(sprintf('%s is %s: Drupal is removing it. It is not enabled through MCP; a person can, on the Extend page.', $which($name), $lifecycle));
      }
      if ($lifecycle === ExtensionLifecycle::EXPERIMENTAL && !$allowExperimental) {
        return $refuse(sprintf('%s is experimental: it may change or be removed. Call again with allow_experimental true if the user wants it.', $which($name)));
      }
      // The versions it asks of the modules it needs, as the Extend page
      // reads them (ModuleDependencyMessageTrait).
      foreach ($extension->requires as $needed => $constraint) {
        if (!$constraint instanceof Dependency || !isset($all[$needed])) {
          continue;
        }
        $version = preg_replace('/^(' . \Drupal::CORE_COMPATIBILITY . '\-)/', '', (string) ($all[$needed]->info['version'] ?? ''));
        if (!$constraint->isCompatible((string) $version)) {
          return $refuse(sprintf("'%s' needs %s %s, and the codebase has %s.", $name, $needed, $constraint->getConstraintString(), $all[$needed]->info['version'] ?? 'no version'));
        }
      }
    }

    foreach ($enable as $name) {
      if (($problems = $this->installProblems($name)) !== NULL) {
        return $refuse(sprintf("Drupal's checks before installing '%s' fail: %s", $name, $problems));
      }
    }
    return ['enable' => $enable, 'refusal' => NULL];
  }

  /**
   * Enables a module and the modules it needs.
   *
   * @param string $module
   *   The module's machine name.
   * @param bool $allowExperimental
   *   Whether an experimental module may be enabled.
   *
   * @return array<string, mixed>
   *   The result: enabled, new_permissions, message; or the error.
   */
  public function enable(string $module, bool $allowExperimental = FALSE): array {
    if (!$this->accessManager->hasScope(AccessManager::SCOPE_ADMIN) || $this->accessManager->isReadOnlyMode()) {
      return [
        'success' => FALSE,
        'error' => 'Enabling a module requires the admin scope, and a site that is not in read-only mode.',
        'code' => 'INSUFFICIENT_SCOPE',
      ];
    }
    // A module's install may make content and change any setting, so
    // config-only mode refuses it, as it refuses a recipe.
    if (!$this->accessManager->isWriteKindAllowed(AccessManager::WRITE_KIND_CONTENT)) {
      return [
        'success' => FALSE,
        'error' => sprintf("The module '%s' is refused in config-only mode: a module's install can make content and change any setting. Nothing was enabled.", $module),
        'code' => 'ACCESS_DENIED',
      ];
    }
    // Drupal's own permission for it, as the Extend page asks, on every
    // site (not only where MCP Tools follows Drupal's access).
    if (!$this->currentUser->hasPermission('administer modules')) {
      return [
        'success' => FALSE,
        'error' => 'This user may not enable a module: that needs the permission "administer modules". Nothing was enabled.',
        'code' => 'ACCESS_DENIED',
      ];
    }

    $plan = $this->plan($module, $allowExperimental);
    if ($plan['refusal'] !== NULL) {
      $this->auditLogger->logFailure('enable_module', 'module', $module, ['error' => $plan['refusal']]);
      return [
        'success' => FALSE,
        'error' => $plan['refusal'] . ' Nothing was enabled.',
        'code' => 'VALIDATION_ERROR',
      ];
    }
    if ($plan['enable'] === []) {
      return [
        'success' => TRUE,
        'data' => [
          'enabled' => [],
          'new_permissions' => [],
          'message' => sprintf("The module '%s' is already enabled. Nothing was done.", $module),
        ],
      ];
    }

    // The write limits count a call that enables something, not a refusal.
    $access = $this->accessManager->checkWriteAccess('admin', 'module');
    if (!$access['allowed']) {
      return [
        'success' => FALSE,
        'error' => (string) $access['reason'] . ' Nothing was enabled.',
        'code' => $access['code'] ?? 'ACCESS_DENIED',
        'retry_after' => $access['retry_after'] ?? NULL,
      ];
    }

    // Written before the install: a module's install may change any
    // setting, MCP Tools' audit log among them.
    $this->auditLogger->logSensitive('enable_module_start', 'module', $module, ['enable' => $plan['enable']]);
    $before = array_keys($this->moduleHandler->getModuleList());
    try {
      $this->moduleInstaller->install($plan['enable'], TRUE);
    }
    catch (\Throwable $e) {
      $now = $this->enabledSince($before);
      $this->auditLogger->logFailure('enable_module', 'module', $module, [
        'error' => $e->getMessage(),
        'enabled' => $now,
      ]);
      return [
        'success' => FALSE,
        'error' => sprintf("Drupal could not enable '%s': %s %s", $module, $e->getMessage(), $now === [] ? 'Nothing was enabled.' : 'Enabled before it stopped: ' . implode(', ', $now) . '.'),
        'code' => 'INSTALL_FAILED',
      ];
    }

    // What got enabled, by the module list itself: an install can enable
    // more than was planned.
    $enabled = $this->enabledSince($before);
    $newPermissions = $this->permissionsNoRoleHas($enabled);
    $this->auditLogger->logSensitive('enable_module', 'module', $module, [
      'enabled' => $enabled,
      'new_permissions' => $newPermissions,
    ]);
    $others = array_values(array_diff($enabled, [$module]));
    $message = sprintf("Enabled the module '%s'%s.", $module, $others === [] ? '' : ', and with it: ' . implode(', ', $others));
    if ($newPermissions !== []) {
      $message .= sprintf(' No role has their new permissions yet (%s); mcp_structure_grant_permissions grants them, if the user wants.', implode(', ', $newPermissions));
    }
    return [
      'success' => TRUE,
      'data' => [
        'enabled' => $enabled,
        'new_permissions' => $newPermissions,
        'message' => $message,
      ],
    ];
  }

  /**
   * The modules enabled now that were not before.
   *
   * @param string[] $before
   *   The modules enabled before.
   *
   * @return string[]
   *   The names.
   */
  private function enabledSince(array $before): array {
    $now = array_keys($this->kernel->getContainer()->get('module_handler')->getModuleList());
    return array_values(array_diff($now, $before));
  }

  /**
   * What Drupal's checks before an install say against it, or NULL.
   *
   * The same check the Extend page makes (hook_requirements at install, or
   * the module's install requirements class). It reports through the
   * messenger; its messages are taken from there and the others kept.
   */
  private function installProblems(string $module): ?string {
    include_once $this->kernel->getAppRoot() . '/core/includes/install.inc';
    $kept = $this->messenger->messagesByType('error');
    $this->messenger->deleteByType('error');
    try {
      $ok = drupal_check_module($module);
      $said = $this->messenger->messagesByType('error');
    }
    finally {
      $this->messenger->deleteByType('error');
      foreach ($kept as $message) {
        $this->messenger->addError($message);
      }
    }
    if ($ok) {
      return NULL;
    }
    $said = array_map(static fn ($message): string => trim(strip_tags((string) $message)), $said);
    return $said === [] ? 'it says it cannot be installed here.' : implode(' ', $said);
  }

  /**
   * The permissions of these modules that no role has.
   *
   * An administrator role has every permission; it is not counted.
   *
   * @param string[] $modules
   *   The modules.
   *
   * @return string[]
   *   The permissions.
   */
  private function permissionsNoRoleHas(array $modules): array {
    $container = $this->kernel->getContainer();
    $theirs = [];
    foreach ($container->get('user.permissions')->getPermissions() as $permission => $definition) {
      if (in_array($definition['provider'] ?? '', $modules, TRUE)) {
        $theirs[] = $permission;
      }
    }
    $held = [];
    foreach ($container->get('entity_type.manager')->getStorage('user_role')->loadMultiple() as $role) {
      if (!$role->isAdmin()) {
        $held = array_merge($held, $role->getPermissions());
      }
    }
    return array_values(array_diff($theirs, $held));
  }

  /**
   * Module names close to one that is not there.
   *
   * @param string $name
   *   The name given.
   * @param string[] $names
   *   The names of the modules in the codebase.
   *
   * @return string[]
   *   Up to three close names, the closest first.
   */
  private function closeNames(string $name, array $names): array {
    $distances = [];
    foreach ($names as $candidate) {
      $distance = levenshtein($name, (string) $candidate);
      if ($distance <= max(2, intdiv(strlen($name), 4))) {
        $distances[$candidate] = $distance;
      }
    }
    asort($distances);
    return array_slice(array_keys($distances), 0, 3);
  }

}
