<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Form;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\mcp_tools\Service\OtherModules;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configure MCP Tools settings.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * The Tool API plugin manager: which other modules have tools.
   *
   * Protected, not private readonly: a cached form is serialized, and
   * Drupal puts back only what it can reach.
   */
  protected ?PluginManagerInterface $toolManager = NULL;

  /**
   * The module list, for the names of those modules.
   */
  protected ?ModuleExtensionList $moduleList = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->toolManager = $container->get('plugin.manager.tool');
    $form->moduleList = $container->get('extension.list.module');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'mcp_tools_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['mcp_tools.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('mcp_tools.settings');

    $this->buildModeSection($form, $config);
    $this->buildAccessSection($form, $config);
    $this->buildRateLimitingSection($form, $config);
    $this->buildReadLimitsSection($form, $config);
    $this->buildOutputSection($form, $config);
    $this->buildSsrfSection($form, $config);
    $this->buildProductionWarning($form);

    return parent::buildForm($form, $form_state);
  }

  /**
   * Build the mode selector section.
   */
  private function buildModeSection(array &$form, $config): void {
    $form['mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Configuration Mode'),
      '#description' => $this->t('Select a preset to quickly configure MCP Tools for your environment. Selecting a mode will apply recommended settings below.'),
      '#options' => [
        'development' => $this->t('Development - Full access, no restrictions'),
        'staging' => $this->t('Staging - Config-only, rate limited, audited'),
        'production' => $this->t('Production - Read-only, rate limited, audited'),
        'custom' => $this->t('Custom - Configure manually'),
      ],
      '#default_value' => $config->get('mode') ?? 'development',
      '#weight' => -200,
    ];

    $form['mode_description'] = [
      '#type' => 'markup',
      '#markup' => '<div class="description">' .
        '<strong>' . $this->t('Mode presets:') . '</strong><br>' .
        '<em>' . $this->t('Development:') . '</em> ' . $this->t('Read + Write scopes, no rate limiting, no audit logging. Best for local development.') . '<br>' .
        '<em>' . $this->t('Staging:') . '</em> ' . $this->t('Config-only mode (no content writes), rate limiting enabled, audit logging enabled.') . '<br>' .
        '<em>' . $this->t('Production:') . '</em> ' . $this->t('Read-only mode, strict rate limits, audit logging enabled. Safest for production.') .
        '</div>',
      '#weight' => -199,
    ];
  }

  /**
   * Build the access control section.
   */
  private function buildAccessSection(array &$form, $config): void {
    $form['access'] = [
      '#type' => 'details',
      '#title' => $this->t('Access Control'),
      '#open' => TRUE,
    ];

    $form['access']['read_only_mode'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Global read-only mode'),
      '#description' => $this->t('When enabled, ALL write operations are blocked site-wide. <strong>Recommended for production environments.</strong>'),
      '#default_value' => $config->get('access.read_only_mode') ?? FALSE,
    ];

    $form['access']['config_only_mode'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Config-only mode'),
      '#description' => $this->t('When enabled, write tools are restricted to configuration changes (e.g., content types, fields, views). Content mutations (nodes, media, users) and operational actions (cache/cron) are blocked unless explicitly allowed below. Recipes are refused too while content is not allowed: a recipe can bring content and change any setting, this one among them.'),
      '#default_value' => $config->get('access.config_only_mode') ?? FALSE,
    ];

    $form['access']['config_only_allowed_write_kinds'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed write types in config-only mode'),
      '#description' => $this->t('Recommended: allow "Config" only. Enabling additional types reduces safety.'),
      '#options' => [
        'config' => $this->t('Config - Configuration changes'),
        'ops' => $this->t('Ops - Operational actions (cache/cron/indexing)'),
        'content' => $this->t('Content - Content/entity changes (nodes/media/users)'),
      ],
      '#default_value' => $config->get('access.config_only_allowed_write_kinds') ?? ['config'],
      '#states' => [
        'visible' => [
          ':input[name="config_only_mode"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['access']['default_scopes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Default connection scopes'),
      '#description' => $this->t('Scopes granted when no trusted scope override is present. Overrides (header/query/env) are optional and are always limited by the "Allowed scopes" setting.'),
      '#options' => [
        'read' => $this->t('Read - Allow read operations'),
        'write' => $this->t('Write - Allow write operations (content, structure changes)'),
        'admin' => $this->t('Admin - Allow administrative operations (recipe application)'),
      ],
      '#default_value' => $config->get('access.default_scopes') ?? ['read'],
    ];

    $form['access']['allowed_scopes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Allowed scopes (maximum)'),
      '#description' => $this->t('Maximum scopes that can ever be granted to an MCP connection. Any requested scopes (an API key, a header, the query, the environment, a server profile, or --scope on the command line) are intersected with this list. <strong>Recommended:</strong> do not allow "admin" unless strictly needed.'),
      '#options' => [
        'read' => $this->t('Read'),
        'write' => $this->t('Write'),
        'admin' => $this->t('Admin'),
      ],
      '#default_value' => $config->get('access.allowed_scopes') ?? ['read', 'write'],
    ];

    $form['access']['trust_scopes_via_header'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Trust X-MCP-Scope header'),
      '#description' => $this->t('Allow MCP clients to request scopes via the HTTP header. <strong>Unsafe on public endpoints</strong> unless you strip/overwrite this header at a trusted reverse proxy.'),
      '#default_value' => $config->get('access.trust_scopes_via_header') ?? FALSE,
    ];

    $form['access']['trust_scopes_via_query'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Trust mcp_scope query parameter'),
      '#description' => $this->t('Allow MCP clients to request scopes via URL query parameter. <strong>Not recommended</strong> except for local development.'),
      '#default_value' => $config->get('access.trust_scopes_via_query') ?? FALSE,
    ];

    $form['access']['trust_scopes_via_env'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Trust MCP_SCOPE environment variable'),
      '#description' => $this->t('Allow scope selection via the MCP_SCOPE environment variable (primarily for Drush/STDIO transport).'),
      '#default_value' => $config->get('access.trust_scopes_via_env') ?? TRUE,
    ];

    $form['access']['audit_logging'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable audit logging'),
      '#description' => $this->t('Log all MCP operations to the watchdog. Recommended for security auditing.'),
      '#default_value' => $config->get('access.audit_logging') ?? TRUE,
    ];

    $form['access']['confirm_destructive_tools'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Strong calls need a confirmation'),
      '#description' => $this->t('Three kinds of call are run after the user of the client confirmed them, when the client can ask: a tool that declares itself destructive, a grant of a permission for trusted roles only, and a recipe that was written through MCP and that no person has reviewed. With this ticked, such a call is refused where nobody can be asked: a client that cannot ask, the Drupal AI bridge, MCP Server with the MCP Tools Policy submodule. Without it the call runs there, and the audit log says so. A new site has it ticked.'),
      '#default_value' => $config->get('access.confirm_destructive_tools') ?? FALSE,
    ];

    $form['access']['entity_access'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Tools follow Drupal entity access'),
      '#description' => $this->t('A tool may then do to a node, a media item or a user what the tool user may do on the site: edit a node only with permission to edit it, read the log only with permission to see it. Without it the MCP Tools permission of a category decides alone. Give the tool user the Drupal permissions it needs before you tick this. A new site has it ticked.'),
      '#default_value' => $config->get('access.entity_access') ?? FALSE,
    ];

    $form['access']['list_all_tools'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('List every tool'),
      '#description' => $this->t('By default a connection is shown the tools it may call, going by its scopes, the modes above and the permissions of its user. Tick this to list every tool. A tool a connection may not call is refused either way.'),
      '#default_value' => $config->get('access.list_all_tools') ?? FALSE,
    ];

    // Which other modules' tools a connection that offers all tools offers.
    $providers = $this->toolManager !== NULL ? OtherModules::providers($this->toolManager) : [];
    if ($providers !== []) {
      $options = [];
      foreach ($providers as $module => $count) {
        $name = $this->moduleList?->exists($module) ? $this->moduleList->getName($module) : $module;
        $options[$module] = $this->formatPlural($count, '@name (@module): 1 tool', '@name (@module): @count tools', [
          '@name' => $name,
          '@module' => $module,
        ]);
      }
      $chosen = OtherModules::chosen() ?? array_keys($providers);
      $form['access']['other_modules'] = [
        '#type' => 'checkboxes',
        '#title' => $this->t('Tools of other modules'),
        '#description' => $this->t('Where a connection offers all Tool API tools (the HTTP endpoint\'s "Expose all Tool API tools", a server profile\'s include_all_tools, --all-tools on STDIO), the tools of the modules ticked here are offered with MCP Tools\' own, under the same rules. A module left unticked, and one enabled after this is saved, is not offered until it is ticked.'),
        '#options' => $options,
        '#default_value' => array_values(array_intersect($chosen, array_keys($options))),
      ];
    }
  }

  /**
   * Build the rate limiting section.
   */
  private function buildRateLimitingSection(array &$form, $config): void {
    $form['rate_limiting'] = [
      '#type' => 'details',
      '#title' => $this->t('Rate Limiting'),
      '#description' => $this->t('Protect against DoS attacks and runaway AI operations by limiting write operations per client.'),
      '#open' => TRUE,
    ];

    $form['rate_limiting']['rate_limiting_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable rate limiting'),
      '#description' => $this->t('When enabled, write operations are limited per client. <strong>Recommended for production.</strong>'),
      '#default_value' => $config->get('rate_limiting.enabled') ?? FALSE,
    ];

    $form['rate_limiting']['trust_client_id_header'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Trust X-MCP-Client-Id header for rate limiting'),
      '#description' => $this->t('When enabled, rate limiting will bucket by IP + X-MCP-Client-Id. Leave disabled unless you control the clients (header spoofing can bypass per-client limits).'),
      '#default_value' => $config->get('rate_limiting.trust_client_id_header') ?? FALSE,
      '#states' => [
        'visible' => [
          ':input[name="rate_limiting_enabled"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $rateLimitFields = [
      'max_writes_per_minute' => [
        'Maximum writes per minute',
        'Maximum write operations allowed per minute per client.',
        30, 1, 1000,
      ],
      'max_writes_per_hour' => [
        'Maximum writes per hour',
        'Maximum write operations allowed per hour per client.',
        500, 1, 10000,
      ],
      'max_deletes_per_hour' => [
        'Maximum deletes per hour',
        'Maximum delete operations allowed per hour per client. Delete operations are more dangerous.',
        50, 1, 1000,
      ],
      'max_structure_changes_per_hour' => [
        'Maximum structure changes per hour',
        'Maximum structural changes (content types, fields, roles) per hour. These affect site architecture.',
        100, 1, 1000,
      ],
    ];

    foreach ($rateLimitFields as $key => [$title, $desc, $default, $min, $max]) {
      $form['rate_limiting'][$key] = [
        '#type' => 'number',
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        '#title' => $this->t($title),
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        '#description' => $this->t($desc),
        '#default_value' => $config->get('rate_limiting.' . $key) ?? $default,
        '#min' => $min,
        '#max' => $max,
        '#states' => [
          'visible' => [
            ':input[name="rate_limiting_enabled"]' => ['checked' => TRUE],
          ],
        ],
      ];
    }
  }

  /**
   * Build the read operation limits section.
   */
  private function buildReadLimitsSection(array &$form, $config): void {
    $form['rate_limits'] = [
      '#type' => 'details',
      '#title' => $this->t('Read Operation Limits'),
      '#description' => $this->t('Limits for expensive read operations that could impact site performance.'),
      '#open' => FALSE,
    ];

    $form['rate_limits']['broken_link_max_per_hour'] = [
      '#type' => 'number',
      '#title' => $this->t('Broken link scans per hour'),
      '#default_value' => $config->get('rate_limits.broken_link_scan.max_per_hour') ?? 10,
      '#min' => 1,
      '#max' => 100,
    ];

    $form['rate_limits']['broken_link_max_urls'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum URLs per broken link scan'),
      '#default_value' => $config->get('rate_limits.broken_link_scan.max_urls_per_scan') ?? 500,
      '#min' => 10,
      '#max' => 5000,
    ];

    $form['rate_limits']['content_search_per_minute'] = [
      '#type' => 'number',
      '#title' => $this->t('Content searches per minute'),
      '#default_value' => $config->get('rate_limits.content_search.max_per_minute') ?? 30,
      '#min' => 1,
      '#max' => 100,
    ];
  }

  /**
   * Build the output settings section.
   */
  private function buildOutputSection(array &$form, $config): void {
    $form['output'] = [
      '#type' => 'details',
      '#title' => $this->t('Output Settings'),
      '#open' => FALSE,
    ];

    $form['output']['max_items'] = [
      '#type' => 'number',
      '#title' => $this->t('Maximum items in list operations'),
      '#description' => $this->t('Maximum number of items returned by list tools.'),
      '#default_value' => $config->get('output.max_items') ?? 100,
      '#min' => 10,
      '#max' => 1000,
    ];

    $form['output']['include_sensitive'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include sensitive information'),
      '#description' => $this->t('<strong>Warning:</strong> When enabled, every connection that may use the configuration tools gets passwords and keys stored in configuration. Only enable for trusted environments.'),
      '#default_value' => $config->get('output.include_sensitive') ?? FALSE,
    ];
  }

  /**
   * Build the SSRF protection section.
   */
  private function buildSsrfSection(array &$form, $config): void {
    $form['ssrf'] = [
      '#type' => 'details',
      '#title' => $this->t('SSRF Protection'),
      '#description' => $this->t('Server-Side Request Forgery protection for URL fetching operations.'),
      '#open' => FALSE,
    ];

    $form['ssrf']['allowed_hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed hosts'),
      '#description' => $this->t('One host pattern per line. Supports wildcards (*.example.com). Leave empty to disable URL fetching.'),
      '#default_value' => implode("\n", $config->get('allowed_hosts') ?? ['localhost', '*.local']),
      '#rows' => 5,
    ];
  }

  /**
   * Build the production warning section.
   */
  private function buildProductionWarning(array &$form): void {
    $form['production_warning'] = [
      '#type' => 'markup',
      '#markup' => '<div class="messages messages--warning">' .
        '<h3>' . $this->t('Production Environment Warning') . '</h3>' .
        '<p>' . $this->t('MCP Tools is designed primarily for <strong>local development and prototyping</strong>. If you must use it in production:') . '</p>' .
        '<ul>' .
        '<li>' . $this->t('Enable read-only mode') . '</li>' .
        '<li>' . $this->t('Or enable config-only mode') . '</li>' .
        '<li>' . $this->t('Enable rate limiting') . '</li>' .
        '<li>' . $this->t('Enable audit logging') . '</li>' .
        '<li>' . $this->t('Restrict default scopes to "read" only') . '</li>' .
        '<li>' . $this->t('Use IP allowlisting at the web server level') . '</li>' .
        '<li>' . $this->t('Monitor audit logs regularly') . '</li>' .
        '</ul>' .
        '</div>',
      '#weight' => -100,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(
    array &$form,
    FormStateInterface $form_state,
  ): void {
    $config = $this->config('mcp_tools.settings');

    $mode = $form_state->getValue('mode') ?? 'custom';
    $previousMode = $config->get('mode') ?? 'custom';
    $config->set('mode', $mode);

    $config->set('access.read_only_mode', (bool) $form_state->getValue('read_only_mode'));
    $config->set('access.config_only_mode', (bool) $form_state->getValue('config_only_mode'));
    $kinds = array_filter($form_state->getValue('config_only_allowed_write_kinds') ?? []);
    if (empty($kinds)) {
      $kinds = ['config'];
    }
    $config->set('access.config_only_allowed_write_kinds', array_values($kinds));

    $allowedScopes = array_filter($form_state->getValue('allowed_scopes') ?? []);
    if (empty($allowedScopes)) {
      $allowedScopes = ['read'];
    }
    $config->set('access.allowed_scopes', array_values($allowedScopes));

    $scopes = array_filter($form_state->getValue('default_scopes'));
    // Ensure defaults cannot exceed allowed scopes.
    $defaultScopes = array_values(array_intersect($scopes, $allowedScopes));
    // None ticked is read only, as the access manager takes it.
    if (empty($defaultScopes)) {
      $defaultScopes = array_values(array_intersect(['read'], $allowedScopes));
    }
    $config->set('access.default_scopes', $defaultScopes);

    $config->set('access.trust_scopes_via_header', (bool) $form_state->getValue('trust_scopes_via_header'));
    $config->set('access.trust_scopes_via_query', (bool) $form_state->getValue('trust_scopes_via_query'));
    $config->set('access.trust_scopes_via_env', (bool) $form_state->getValue('trust_scopes_via_env'));

    $config->set('access.audit_logging', (bool) $form_state->getValue('audit_logging'));
    $config->set('access.list_all_tools', (bool) $form_state->getValue('list_all_tools'));
    // Saved only where the choice was shown: a site with no other module's
    // tools has not chosen yet.
    if (isset($form['access']['other_modules'])) {
      $config->set('access.other_modules', array_values(array_map('strval', array_keys(array_filter((array) $form_state->getValue('other_modules'))))));
    }
    $config->set('access.confirm_destructive_tools', (bool) $form_state->getValue('confirm_destructive_tools'));
    $config->set('access.entity_access', (bool) $form_state->getValue('entity_access'));

    // Rate limiting settings.
    $config->set('rate_limiting.enabled', (bool) $form_state->getValue('rate_limiting_enabled'));
    $config->set('rate_limiting.trust_client_id_header', (bool) $form_state->getValue('trust_client_id_header'));
    $config->set('rate_limiting.max_writes_per_minute', (int) $form_state->getValue('max_writes_per_minute'));
    $config->set('rate_limiting.max_writes_per_hour', (int) $form_state->getValue('max_writes_per_hour'));
    $config->set('rate_limiting.max_deletes_per_hour', (int) $form_state->getValue('max_deletes_per_hour'));
    $config->set('rate_limiting.max_structure_changes_per_hour', (int) $form_state->getValue('max_structure_changes_per_hour'));

    // Read rate limits.
    $config->set('rate_limits.broken_link_scan.max_per_hour', (int) $form_state->getValue('broken_link_max_per_hour'));
    $config->set('rate_limits.broken_link_scan.max_urls_per_scan', (int) $form_state->getValue('broken_link_max_urls'));
    $config->set('rate_limits.content_search.max_per_minute', (int) $form_state->getValue('content_search_per_minute'));

    // Output settings.
    $config->set('output.max_items', (int) $form_state->getValue('max_items'));
    $config->set('output.include_sensitive', (bool) $form_state->getValue('include_sensitive'));

    // SSRF settings.
    $hosts = array_values(array_filter(array_map('trim', explode("\n", $form_state->getValue('allowed_hosts')))));
    $config->set('allowed_hosts', $hosts);

    // A preset chosen now, after the fields of the form: those still hold
    // the values from before, and applied last they undid the preset while
    // the form said it was applied (audit before 1.0.0). Saved again with
    // the same mode, a setting changed by hand holds.
    $presets = $this->getPresets();
    if ($mode !== 'custom' && $mode !== $previousMode
      && isset($presets[$mode])) {
      foreach ($presets[$mode] as $key => $value) {
        $config->set($key, $value);
      }
      $this->messenger()->addStatus($this->t('Applied @mode mode preset settings.', ['@mode' => $mode]));
    }

    // OtherModulesSubscriber clears the cached tool lists when the choice
    // of other modules changed.
    $config->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * Returns environment presets for quick configuration.
   *
   * @return array<string,
   *   array<string, mixed>>
   */
  private function getPresets(): array {
    return [
      'development' => [
        'access.read_only_mode' => FALSE,
        'access.config_only_mode' => FALSE,
        'access.default_scopes' => ['read', 'write'],
        'access.allowed_scopes' => ['read', 'write', 'admin'],
        'access.audit_logging' => FALSE,
        'rate_limiting.enabled' => FALSE,
      ],
      'staging' => [
        'access.read_only_mode' => FALSE,
        'access.config_only_mode' => TRUE,
        'access.config_only_allowed_write_kinds' => ['config'],
        'access.default_scopes' => ['read', 'write'],
        'access.allowed_scopes' => ['read', 'write'],
        'access.audit_logging' => TRUE,
        'rate_limiting.enabled' => TRUE,
        'rate_limiting.max_writes_per_minute' => 20,
        'rate_limiting.max_writes_per_hour' => 200,
      ],
      'production' => [
        'access.read_only_mode' => TRUE,
        'access.config_only_mode' => FALSE,
        'access.default_scopes' => ['read'],
        'access.allowed_scopes' => ['read'],
        'access.audit_logging' => TRUE,
        'rate_limiting.enabled' => TRUE,
        'rate_limiting.max_writes_per_minute' => 10,
        'rate_limiting.max_writes_per_hour' => 100,
      ],
    ];
  }

}
