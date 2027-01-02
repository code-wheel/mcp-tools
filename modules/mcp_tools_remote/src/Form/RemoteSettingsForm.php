<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\Core\Url;
use Drupal\mcp_tools_remote\Access\AllowedIpLine;
use Drupal\mcp_tools_remote\Service\ApiKeyManager;
use Drupal\user\Entity\User;
use Drupal\user\PermissionHandlerInterface;
use Drupal\mcp_tools_remote\Service\ExecutionAccount;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Configuration form for the MCP Tools remote HTTP endpoint.
 */
class RemoteSettingsForm extends ConfigFormBase {

  public function __construct(
    protected ApiKeyManager $apiKeyManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PermissionHandlerInterface $permissionHandler,
    protected PasswordGeneratorInterface $passwordGenerator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('mcp_tools_remote.api_key_manager'),
      $container->get('entity_type.manager'),
      $container->get('user.permissions'),
      $container->get('password_generator'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'mcp_tools_remote_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['mcp_tools_remote.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('mcp_tools_remote.settings');

    // Enter in a text field presses the first button of the form. That was
    // "Create MCP Executor Account", which changes the account of every key,
    // or a Revoke. So a Save comes first, not seen and not reached by Tab.
    $form['save_on_enter'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save configuration'),
      '#attributes' => [
        'class' => ['visually-hidden'],
        'tabindex' => '-1',
        'aria-hidden' => 'true',
      ],
    ];

    $form['warning'] = [
      '#type' => 'markup',
      '#markup' => '<div class="messages messages--warning"><p>' .
        $this->t('This module is experimental and should only be used on trusted internal networks. Prefer the STDIO transport (`mcp_tools_stdio`) for local development. Remote execution as uid 1 is blocked unless explicitly enabled below.') .
        '</p></div>',
    ];

    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable HTTP endpoint'),
      '#description' => $this->t('Expose MCP Tools at <code>/_mcp_tools</code>.'),
      '#default_value' => (bool) $config->get('enabled'),
    ];

    $form['allowed_ips'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed client IPs (optional)'),
      '#description' => $this->t('When provided, only these IPs/CIDRs may access the endpoint. One per line (examples: <code>127.0.0.1</code>, <code>10.0.0.0/8</code>). Leave empty to allow any IP (not recommended).'),
      '#default_value' => implode("\n", $config->get('allowed_ips') ?? []),
      '#rows' => 4,
    ];

    $form['allowed_origins'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Allowed origins'),
      '#description' => $this->t('The host names this endpoint answers, one per line, against DNS rebinding. Needed for any address other than localhost: list the exact host name a client calls (<code>example.com</code>, or a tunnel address), or the endpoint refuses its requests with a 403 and logs the host. A wildcard (<code>*.example.com</code>) matches the <code>Origin</code> and <code>Referer</code> of a request, but not its <code>Host</code>, so list each host name too. If empty, only localhost is answered, and a request with an <code>Origin</code> header must match the request <code>Host</code>.'),
      '#default_value' => implode("\n", $config->get('allowed_origins') ?? []),
      '#rows' => 4,
    ];

    // Load the current execution user for the autocomplete default.
    $uid = (int) ($config->get('uid') ?? 0);
    $executionUser = NULL;
    if ($uid > 1) {
      $executionUser = $this->entityTypeManager->getStorage('user')->load($uid);
    }

    // Check if mcp_executor user already exists.
    $existingExecutor = $this->entityTypeManager->getStorage('user')
      ->loadByProperties(['name' => 'mcp_executor']);
    $executorExists = !empty($existingExecutor);

    // The values below are read as execution_user_wrapper > execution_user
    // and > use_uid1. Without #tree Drupal files them at the top level, the
    // form found neither, and every save set the user back to none.
    $form['execution_user_wrapper'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Execution User'),
      '#tree' => TRUE,
    ];

    $form['execution_user_wrapper']['execution_user'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Select user'),
      '#description' => $this->t('Tools execute as this user for attribution and access control. Use a dedicated service account. <strong>uid 1 requires explicit override below.</strong>'),
      '#target_type' => 'user',
      '#selection_settings' => [
        'include_anonymous' => FALSE,
      ],
      '#default_value' => $executionUser,
    ];

    if (!$executionUser && $uid !== 0) {
      $form['execution_user_wrapper']['execution_user']['#description'] .= '<br><strong>' . $this->t('Warning: Previously configured user (uid @uid) no longer exists.', ['@uid' => $uid]) . '</strong>';
    }

    $form['execution_user_wrapper']['use_uid1'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use site admin (uid 1)'),
      '#description' => $this->t('Run tools as the main admin account. For local/dev only; enables the uid 1 override.'),
      // Ticked only when uid 1 is the user in use and somebody allowed it.
      // "uid 1 is allowed" with another user set must not switch the user
      // to uid 1 on save, and uid 1 alone must not allow it.
      '#default_value' => $uid === 1 && (bool) $config->get('allow_uid1'),
    ];

    if (!$executorExists) {
      $form['execution_user_wrapper']['create_executor'] = [
        '#type' => 'submit',
        '#value' => $this->t('Create MCP Executor Account'),
        '#submit' => ['::createExecutorAccount'],
        '#limit_validation_errors' => [],
        '#attributes' => ['class' => ['button--secondary']],
        '#states' => [
          'visible' => [
            ':input[name="execution_user_wrapper[use_uid1]"]' => ['checked' => FALSE],
          ],
        ],
      ];
      $form['execution_user_wrapper']['create_executor_help'] = [
        '#type' => 'markup',
        '#markup' => '<p class="description">' . $this->t('Or create a dedicated <code>mcp_executor</code> service account.') . '</p>',
        '#states' => [
          'visible' => [
            ':input[name="execution_user_wrapper[use_uid1]"]' => ['checked' => FALSE],
          ],
        ],
      ];
    }
    else {
      $executor = reset($existingExecutor);
      $form['execution_user_wrapper']['executor_exists'] = [
        '#type' => 'markup',
        '#markup' => '<p class="messages messages--status">' . $this->t('The <code>mcp_executor</code> account exists (uid @uid). You can select it above.', ['@uid' => $executor->id()]) . '</p>',
        '#states' => [
          'visible' => [
            ':input[name="execution_user_wrapper[use_uid1]"]' => ['checked' => FALSE],
          ],
        ],
      ];
    }

    // Hide user select when using uid 1.
    $form['execution_user_wrapper']['execution_user']['#states'] = [
      'visible' => [
        ':input[name="execution_user_wrapper[use_uid1]"]' => ['checked' => FALSE],
      ],
    ];

    $form['server_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Server name'),
      '#default_value' => (string) ($config->get('server_name') ?? 'Drupal MCP Tools'),
    ];

    $form['server_version'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Server version'),
      '#default_value' => (string) ($config->get('server_version') ?? '1.0.0'),
    ];

    $form['pagination_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Pagination limit'),
      '#default_value' => (int) ($config->get('pagination_limit') ?? 50),
      '#min' => 1,
      '#max' => 1000,
    ];

    $form['include_all_tools'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Expose all Tool API tools'),
      '#description' => $this->t('When disabled (recommended), only tools whose provider starts with <code>mcp_tools</code> are exposed. When enabled, also the tools of the other modules ticked under "Tools of other modules" on the MCP Tools settings page, under the same rules.'),
      '#default_value' => (bool) $config->get('include_all_tools'),
    ];

    $form['gateway_mode'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable gateway mode'),
      '#description' => $this->t('Expose only the gateway tools (discover/info/execute) to reduce tool list size. Execution can still call any allowed tool by name.'),
      '#default_value' => (bool) $config->get('gateway_mode'),
    ];

    $form['keys'] = [
      '#type' => 'details',
      '#title' => $this->t('API keys'),
      '#open' => TRUE,
    ];

    // A key made below is in this answer only: not in the messages, which
    // live in the session, and not in the form cache (createKey()).
    $created = $form_state->get('created_key');
    if (is_array($created)) {
      $url = Url::fromRoute('mcp_tools_remote.handle', [], ['absolute' => TRUE])->toString();
      $json = json_encode([
        'mcpServers' => [
          'drupal' => [
            'type' => 'http',
            'url' => $url,
            'headers' => ['Authorization' => 'Bearer ' . $created['api_key']],
          ],
        ],
      ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
      $form['keys']['created'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--status']],
        'intro' => [
          '#markup' => '<p>' . $this->t('The key %label is made. Copy it now: it is not shown again.', ['%label' => $created['label']]) . '</p>',
        ],
        'key' => [
          '#type' => 'inline_template',
          '#template' => '<pre><code>{{ text }}</code></pre>',
          '#context' => ['text' => $created['api_key']],
        ],
        'claude' => [
          '#type' => 'inline_template',
          '#template' => '<p>{{ label }}</p><pre><code>{{ text }}</code></pre>',
          '#context' => [
            'label' => $this->t('Claude Code:'),
            'text' => sprintf('claude mcp add --transport http drupal %s --header "Authorization: Bearer %s"', $url, $created['api_key']),
          ],
        ],
        'json' => [
          '#type' => 'inline_template',
          '#template' => '<p>{{ label }}</p><pre><code>{{ text }}</code></pre>',
          '#context' => [
            'label' => $this->t('A client that reads an mcpServers file, such as .mcp.json:'),
            'text' => $json,
          ],
        ],
      ];
    }

    $scopes = $this->offeredScopes();
    if (!$this->canMakeKeys()) {
      $form['keys']['new_key_note'] = [
        '#markup' => '<p>' . $this->t('Making a key here also needs the permission "Administer permissions": a key runs tools as the execution user above. Or make one with Drush.') . '</p>',
      ];
    }
    $form['keys']['new_key'] = [
      '#access' => $this->canMakeKeys(),
      '#type' => 'fieldset',
      '#title' => $this->t('Make a key'),
      '#tree' => TRUE,
    ];
    $form['keys']['new_key']['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#description' => $this->t('Who or what the key is for, such as "Claude Code on my laptop".'),
      '#maxlength' => 128,
    ];
    $form['keys']['new_key']['scopes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Scopes'),
      '#description' => $this->t('What a connection with this key may do. Only the scopes this site allows (MCP Tools settings) are offered.'),
      '#options' => array_combine($scopes, $scopes),
      '#default_value' => in_array('read', $scopes, TRUE) ? ['read'] : [],
    ];
    $form['keys']['new_key']['ttl'] = [
      '#type' => 'select',
      '#title' => $this->t('Ends after'),
      '#options' => [
        86400 => $this->t('1 day'),
        604800 => $this->t('7 days'),
        2592000 => $this->t('30 days'),
        7776000 => $this->t('90 days'),
        0 => $this->t('Never'),
      ],
      '#default_value' => 2592000,
    ];
    $form['keys']['new_key']['create'] = [
      '#type' => 'submit',
      '#value' => $this->t('Make the key'),
      '#name' => 'create_key',
      '#validate' => ['::validateNewKey'],
      '#submit' => ['::createKey'],
      '#limit_validation_errors' => [['new_key']],
      '#attributes' => ['class' => ['button--secondary']],
    ];

    $form['keys']['help'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('Or with Drush:') . '</p><pre><code>' .
        "drush mcp-tools:remote-key-create --label=\"My Key\" --scopes=read --ttl=86400\n" .
        "drush mcp-tools:remote-key-list\n" .
        "drush mcp-tools:remote-key-revoke KEY_ID\n" .
        '</code></pre>',
    ];

    $form['keys']['table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('ID'),
        $this->t('Label'),
        $this->t('Scopes'),
        $this->t('Created'),
        $this->t('Last used'),
        $this->t('Expires'),
        '',
      ],
      '#empty' => $this->t('No keys found.'),
    ];
    foreach ($this->apiKeyManager->listKeys() as $id => $data) {
      $id = (string) $id;
      $row = [];
      $cells = [
        $id,
        $data['label'] ?? '',
        implode(',', $data['scopes'] ?? []),
        $data['created'] ?? '',
        $data['last_used'] ?? '',
        $data['expires'] ?? '',
      ];
      foreach ($cells as $n => $cell) {
        $row['c' . $n] = ['#plain_text' => (string) $cell];
      }
      $row['revoke'] = [
        '#type' => 'submit',
        '#value' => $this->t('Revoke'),
        '#name' => 'revoke_' . preg_replace('/[^A-Za-z0-9_]/', '_', $id),
        '#key_id' => $id,
        '#submit' => ['::revokeKey'],
        '#limit_validation_errors' => [],
        '#attributes' => ['class' => ['button--small', 'button--danger']],
      ];
      $form['keys']['table'][$id] = $row;
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);

    foreach (self::ipLines($form_state) as $line) {
      if (!AllowedIpLine::isValid($line)) {
        $form_state->setErrorByName('allowed_ips', $this->t('%line is not an IP address or a range. Write an address (192.0.2.1, 2001:db8::1), or an address and its bits (10.0.0.0/8: 0 to 32 for IPv4, 0 to 128 for IPv6). Nothing was saved.', ['%line' => $line]));
        break;
      }
    }

    $useUid1 = (bool) $form_state->getValue(['execution_user_wrapper', 'use_uid1']);
    $uid = $useUid1 ? 1 : (int) $form_state->getValue(['execution_user_wrapper', 'execution_user']);
    $enabled = (bool) $form_state->getValue('enabled');

    if ($uid === 1 && !$useUid1) {
      $form_state->setErrorByName('execution_user_wrapper][execution_user', $this->t('To run tools as uid 1, tick "Use site admin (uid 1)". Or select another user.'));
    }

    if ($enabled && $uid === 0) {
      $form_state->setErrorByName('execution_user_wrapper][execution_user', $this->t('An execution user is required when the endpoint is enabled.'));
    }

    // Who every key runs as is who may make a key's: a user with "mcp_tools
    // administer" alone pointed every key at uid 1 (audit of beta43).
    $config = $this->config('mcp_tools_remote.settings');
    // Another account, or uid 1 newly allowed. Taking uid 1's allowance
    // away, with another account set, points nothing anywhere new.
    $changed = $uid !== (int) $config->get('uid') || ($useUid1 && !(bool) $config->get('allow_uid1'));
    if ($changed && !$this->canMakeKeys()) {
      $form_state->setErrorByName('execution_user_wrapper][execution_user', $this->t('Changing the account the keys run as needs the permission "administer permissions", as making a key does.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Save is the first button, so Drupal takes it for a button that is gone,
    // such as the Revoke of a revoked key. That click saves nothing.
    if ($form_state->getTriggeringElement() && !$form_state->isProgrammed() && !self::clicked($form_state)) {
      $this->notClicked($form_state);
      return;
    }

    $allowedIps = self::ipLines($form_state);

    $allowedOrigins = preg_split('/\\R+/', (string) $form_state->getValue('allowed_origins'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $allowedOrigins = array_values(array_filter(array_map('trim', $allowedOrigins)));

    $useUid1 = (bool) $form_state->getValue(['execution_user_wrapper', 'use_uid1']);
    $uid = $useUid1 ? 1 : (int) $form_state->getValue(['execution_user_wrapper', 'execution_user']);

    $this->config('mcp_tools_remote.settings')
      ->set('enabled', (bool) $form_state->getValue('enabled'))
      ->set('uid', $uid)
      ->set('allow_uid1', $useUid1)
      ->set('allowed_ips', $allowedIps)
      ->set('allowed_origins', $allowedOrigins)
      ->set('server_name', (string) $form_state->getValue('server_name'))
      ->set('server_version', (string) $form_state->getValue('server_version'))
      ->set('pagination_limit', (int) $form_state->getValue('pagination_limit'))
      ->set('include_all_tools', (bool) $form_state->getValue('include_all_tools'))
      ->set('gateway_mode', (bool) $form_state->getValue('gateway_mode'))
      ->save();

    parent::submitForm($form, $form_state);
  }

  /**
   * The lines of the IP list, as they are saved.
   *
   * @return string[]
   *   Trimmed lines, without the blank ones.
   */
  private static function ipLines(FormStateInterface $form_state): array {
    $lines = preg_split('/\\R+/', (string) $form_state->getValue('allowed_ips'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    // "0" stays: dropped, a list of it alone was saved empty, no limit.
    return array_values(array_filter(array_map('trim', $lines), 'strlen'));
  }

  /**
   * The scopes a key made here may have: those this site allows.
   *
   * @return string[]
   *   Scope names.
   */
  private function offeredScopes(): array {
    // The endpoint's own fallback when the site sets none.
    $allowed = (array) ($this->config('mcp_tools.settings')->get('access.allowed_scopes') ?? ['read']);
    return array_values(array_intersect(['read', 'write', 'admin'], array_map('strval', $allowed)));
  }

  /**
   * Who may make a key here.
   *
   * A key runs tools as the execution user, which this page lets an
   * administrator of MCP Tools set to uid 1. Keys were made with Drush only;
   * on this page "mcp_tools administer" alone would have been enough for a
   * key of uid 1 (review of beta34, 2026-11-28). Someone who may give any
   * role any permission gains nothing from a key.
   */
  private function canMakeKeys(): bool {
    return $this->currentUser()->hasPermission('administer permissions');
  }

  /**
   * Whether the button Drupal took as clicked was in the request.
   *
   * Drupal takes the first button of the form when the one in the request
   * is not there, as a Revoke of a key that is gone: that was "Create MCP
   * Executor Account" (review of beta34, 2026-11-28).
   */
  private static function clicked(FormStateInterface $form_state): bool {
    $button = $form_state->getTriggeringElement() ?? [];
    $name = (string) ($button['#name'] ?? '');
    return $name !== '' && (string) ($form_state->getUserInput()[$name] ?? '') === (string) ($button['#value'] ?? '');
  }

  /**
   * Says that nothing was done for a click on a button that is gone.
   */
  private function notClicked(FormStateInterface $form_state): void {
    $gone = array_filter(array_keys($form_state->getUserInput()), static fn($name): bool => str_starts_with((string) $name, 'revoke_'));
    $this->messenger()->addWarning($gone !== [] ? $this->t('That key is gone already. Nothing was done.') : $this->t('Nothing was done: the button is not on the page any more.'));
  }

  /**
   * Checks the new key's fields, and only those.
   */
  public function validateNewKey(array &$form, FormStateInterface $form_state): void {
    if (!self::clicked($form_state)) {
      return;
    }
    $new = (array) $form_state->getValue('new_key');
    $label = trim((string) ($new['label'] ?? ''));
    if ($label === '') {
      $form_state->setErrorByName('new_key][label', $this->t('Give the key a label.'));
    }
    // A page sent again (a reload, a second click) would make a second key
    // that nobody saw.
    foreach ($this->apiKeyManager->listKeys() as $data) {
      if ($label !== '' && mb_strtolower(trim((string) ($data['label'] ?? ''))) === mb_strtolower($label)) {
        $form_state->setErrorByName('new_key][label', $this->t('A key named %label is there already. If you did not copy it, revoke it in the list below and make a new one.', ['%label' => $label]));
        break;
      }
    }
    $scopes = array_intersect(array_keys(array_filter((array) ($new['scopes'] ?? []))), $this->offeredScopes());
    if ($scopes === []) {
      $form_state->setErrorByName('new_key][scopes', $this->t('Tick at least one scope.'));
    }
  }

  /**
   * Makes a key and shows it once, with a client config to copy.
   */
  public function createKey(array &$form, FormStateInterface $form_state): void {
    if (!self::clicked($form_state)) {
      $this->notClicked($form_state);
      return;
    }
    if (!$this->canMakeKeys()) {
      $this->messenger()->addError($this->t('Making a key here needs the permission "Administer permissions".'));
      return;
    }
    $new = (array) $form_state->getValue('new_key');
    $label = trim((string) $new['label']);
    $scopes = array_values(array_intersect(array_keys(array_filter((array) $new['scopes'])), $this->offeredScopes()));
    $ttl = (int) ($new['ttl'] ?? 0);
    $created = $this->apiKeyManager->createKey($label, $scopes, $ttl > 0 ? $ttl : NULL);
    $form_state->set('created_key', ['label' => $label, 'api_key' => $created['api_key']]);
    // The form cache would keep the key for hours: this form state stays
    // out of it, and the next click builds the form without the key.
    $form_state->disableCache();
    $form_state->setRebuild();
  }

  /**
   * Revokes the key of the row whose button was clicked.
   */
  public function revokeKey(array &$form, FormStateInterface $form_state): void {
    $id = (string) ($form_state->getTriggeringElement()['#key_id'] ?? '');
    if ($id !== '' && $this->apiKeyManager->revokeKey($id)) {
      $this->messenger()->addStatus($this->t('The key %id is revoked. A client that uses it is refused from now on.', ['%id' => $id]));
    }
    else {
      $this->messenger()->addError($this->t('There is no key %id.', ['%id' => $id]));
    }
  }

  /**
   * Submit handler for creating the MCP executor account.
   */
  public function createExecutorAccount(array &$form, FormStateInterface $form_state): void {
    if (!self::clicked($form_state)) {
      $this->notClicked($form_state);
      return;
    }
    // It makes a role and a user, and the keys run as them: what making a
    // key and an account ask (audit of beta43).
    if (!$this->canMakeKeys() || !$this->currentUser()->hasPermission('administer users')) {
      $this->messenger()->addError($this->t('Creating the executor account needs the permissions "administer permissions" and "administer users".'));
      return;
    }
    // Look at the account before anything is made.
    $existing = $this->entityTypeManager->getStorage('user')
      ->loadByProperties(['name' => 'mcp_executor']);
    $refusal = ExecutionAccount::refusal(reset($existing) ?: NULL, 'mcp_executor');
    if ($refusal !== NULL) {
      $this->messenger()->addError($refusal);
      return;
    }

    // Create the mcp_executor role if it doesn't exist.
    $roles = $this->entityTypeManager->getStorage('user_role');
    if (!$roles->load('mcp_executor')) {
      $role = $roles->create([
        'id' => 'mcp_executor',
        'label' => 'MCP Executor',
      ]);
      $role->grantPermission('access content');

      // The categories most connections start with. Some of their tools
      // write (content, users, cache, cron, moderation): what a key may do
      // of that is its scopes'. The others are added by a person.
      $safeCategories = [
        'site_health',
        'content',
        'config',
        'users',
        'discovery',
        'cache',
        'cron',
        'analysis',
        'moderation',
      ];

      $permissions = $this->permissionHandler->getPermissions();
      $grantedCount = 0;
      foreach ($permissions as $permission => $info) {
        if (!str_starts_with($permission, 'mcp_tools use ')) {
          continue;
        }
        // Extract category from permission
        // (e.g., "mcp_tools use content" -> "content").
        $category = substr(
          $permission, strlen('mcp_tools use ')
        );
        if (in_array($category, $safeCategories, TRUE)) {
          $role->grantPermission($permission);
          $grantedCount++;
        }
      }
      $role->save();
      $this->messenger()->addStatus($this->t('Created <em>MCP Executor</em> role with @count permissions. Some of their tools write too (content and users, for example): give a key the scope "read" only, and it cannot use those. Add other permissions (structure, batch, migration, etc.) manually if needed.', [
        '@count' => $grantedCount,
      ]));
    }

    // Create the mcp_executor user if it doesn't exist.
    if (empty($existing)) {
      $user = User::create([
        'name' => 'mcp_executor',
        'mail' => 'mcp_executor@localhost.invalid',
        'status' => 1,
        'roles' => ['mcp_executor'],
      ]);
      // Set a random password (user won't log in directly).
      $user->setPassword($this->passwordGenerator->generate(32));
      $user->save();

      // Update config with the new user's ID.
      $this->config('mcp_tools_remote.settings')
        ->set('uid', (int) $user->id())
        ->save();

      $this->messenger()->addStatus($this->t('Created <em>mcp_executor</em> user (uid @uid) and configured as the execution user.', [
        '@uid' => $user->id(),
      ]));
    }
    else {
      $user = reset($existing);
      // Just update the config to use this existing user.
      $this->config('mcp_tools_remote.settings')
        ->set('uid', (int) $user->id())
        ->save();

      $this->messenger()->addStatus($this->t('Configured existing <em>mcp_executor</em> user (uid @uid) as the execution user.', [
        '@uid' => $user->id(),
      ]));
    }
  }

}
