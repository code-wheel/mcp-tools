<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Which of the site's OAuth scopes give a token our write or admin scope.
 *
 * A token always reads. Simple OAuth already cuts the user's Drupal
 * permissions to what the token's scopes grant; this decides MCP Tools'
 * own scope on top, as for an API key.
 */
class OAuthSettingsForm extends ConfigFormBase {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'mcp_tools_oauth_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['mcp_tools_oauth.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $options = [];
    foreach ($this->entityTypeManager->getStorage('oauth2_scope')->loadMultiple() as $scope) {
      $name = (string) $scope->getName();
      $options[$name] = $name . ($scope->getDescription() ? ': ' . $scope->getDescription() : '');
    }
    $scopes = (array) ($this->config('mcp_tools_oauth.settings')->get('scopes') ?? []);
    $form['intro'] = [
      '#markup' => '<p>' . $this->t('A token always reads. Its user keeps only the Drupal permissions its scopes grant, as Simple OAuth decides. Here you choose which scopes also give MCP Tools write or admin.') . '</p>',
    ];
    if ($options === []) {
      $form['none'] = [
        '#markup' => '<p>' . $this->t('This site has no OAuth scopes yet. Add them in Simple OAuth first.') . '</p>',
      ];
    }
    foreach (['write' => $this->t('Scopes that give write'), 'admin' => $this->t('Scopes that give admin')] as $key => $title) {
      $chosen = (array) ($scopes[$key] ?? []);
      $form[$key] = [
        '#type' => 'checkboxes',
        '#title' => $title,
        '#options' => $options,
        '#default_value' => array_combine($chosen, $chosen) ?: [],
        '#access' => $options !== [],
      ];
    }
    // The site's OAuth clients: a token works here only for those named.
    $clients = [];
    foreach ($this->entityTypeManager->getStorage('consumer')->loadMultiple() as $consumer) {
      $id = (string) $consumer->get('client_id')->value;
      if ($id !== '') {
        $clients[$id] = $consumer->label() . " ($id)";
      }
    }
    $named = (array) ($this->config('mcp_tools_oauth.settings')->get('clients') ?? []);
    $form['clients'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Clients whose tokens may call MCP Tools'),
      '#description' => $this->t('A token of another client of this site is refused here.'),
      '#options' => $clients,
      '#default_value' => array_combine($named, $named) ?: [],
    ];

    // Clients nobody registered here, known by a document about them.
    $cimd = (array) ($this->config('mcp_tools_oauth.settings')->get('cimd') ?? []);
    $cimdScopes = array_map('strval', (array) ($cimd['scopes'] ?? []));
    $form['cimd'] = [
      '#type' => 'details',
      '#title' => $this->t('Clients known by their client ID document (experimental)'),
      '#open' => !empty($cimd['enabled']),
      '#tree' => TRUE,
    ];
    $form['cimd']['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Take clients that name themselves by a client ID metadata document'),
      '#description' => $this->t('An app nobody registered here (a hosted AI app, say) names itself by the https address of a document about it, and this site makes its client record from that document. Know what this opens: anyone who can reach the login page can make this site fetch such a document from the hosts below, and a user who allows such an app gives it a token with the scopes below, which Simple OAuth takes on this whole site, not only for MCP Tools.'),
      '#default_value' => !empty($cimd['enabled']),
    ];
    $form['cimd']['hosts'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Hosts whose client documents are taken'),
      '#description' => $this->t('One host a line, such as claude.ai. A document on any other host is not fetched. With no host, nothing is taken.'),
      '#default_value' => implode("\n", array_map('strval', (array) ($cimd['hosts'] ?? []))),
      '#rows' => 3,
    ];
    $form['cimd']['scopes'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Scopes such a client may ask for'),
      '#description' => $this->t('It gets no other scope. With no scope, nothing is taken. A change reaches the clients made here when you save; a scope taken away ends their tokens, so their users log in again.'),
      '#options' => $options,
      '#default_value' => array_combine($cimdScopes, $cimdScopes) ?: [],
      '#access' => $options !== [],
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * The hosts typed, one a line: lower case, without blanks or doubles.
   *
   * @return string[]
   *   Host names.
   */
  private static function hosts(FormStateInterface $form_state): array {
    $lines = preg_split('/[\s,]+/', strtolower((string) $form_state->getValue(['cimd', 'hosts'])), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_unique($lines));
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    parent::validateForm($form, $form_state);
    $hosts = self::hosts($form_state);
    foreach ($hosts as $host) {
      // A name, not an address with a scheme or a path, and not an IP.
      if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
        $form_state->setErrorByName('cimd][hosts', $this->t('%host is not a host name. Give the name alone, such as claude.ai: no https://, no path.', ['%host' => $host]));
      }
    }
    if ($form_state->getValue(['cimd', 'enabled'])) {
      if ($hosts === []) {
        $form_state->setErrorByName('cimd][hosts', $this->t('Name at least one host whose client documents are taken, or leave this off.'));
      }
      if (array_filter((array) $form_state->getValue(['cimd', 'scopes'])) === []) {
        $form_state->setErrorByName('cimd][scopes', $this->t('Name at least one scope such a client may ask for, or leave this off.'));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $scopes = [];
    foreach (['write', 'admin'] as $key) {
      $scopes[$key] = array_values(array_map('strval', array_filter((array) $form_state->getValue($key))));
    }
    $this->config('mcp_tools_oauth.settings')
      ->set('scopes', $scopes)
      ->set('clients', array_values(array_map('strval', array_filter((array) $form_state->getValue('clients')))))
      ->set('cimd', [
        'enabled' => (bool) $form_state->getValue(['cimd', 'enabled']),
        'hosts' => self::hosts($form_state),
        'scopes' => array_values(array_map('strval', array_filter((array) $form_state->getValue(['cimd', 'scopes'])))),
      ])
      ->save();
    parent::submitForm($form, $form_state);
  }

}
