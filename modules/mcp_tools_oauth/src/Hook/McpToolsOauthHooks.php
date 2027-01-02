<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;
use Drupal\mcp_tools_oauth\Cimd\ClientDocument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hooks of MCP Tools OAuth.
 */
final class McpToolsOauthHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hooks.
   *
   * Not optional: without it the consent page could not say where an app is
   * from, and asked for a yes all the same. Between an update and the cache
   * rebuild that page is an error.
   */
  public function __construct(
    #[Autowire(service: 'mcp_tools_oauth.cimd_clients')]
    private readonly CimdClients $clients,
  ) {}

  /**
   * Says on the consent page where such a client is from and where it goes.
   *
   * A client known by its document chose its own name. What it did not
   * choose is the address of the document and the address the login goes
   * back to: the page shows both (the MCP specification asks for the host
   * of the redirect address, the draft for the host of the client ID).
   */
  #[Hook('form_simple_oauth_authorize_form_alter')]
  public function consentPage(array &$form, FormStateInterface $form_state): void {
    // The form is built with the OAuth server and the login request.
    $request = $form_state->getBuildInfo()['args'][1] ?? NULL;
    if (!is_object($request) || !method_exists($request, 'getClient')) {
      return;
    }
    $clientId = (string) $request->getClient()->getIdentifier();
    if (!$this->clients->isManaged($clientId)) {
      return;
    }
    // A login that names no redirect address goes to the client's one.
    $registered = $request->getClient()->getRedirectUri();
    $redirect = (string) ($request->getRedirectUri() ?? (is_array($registered) ? reset($registered) : $registered));
    $items = [
      $this->t('This app is not one this site registered. It names itself by the document at %url.', ['%url' => $clientId]),
      $this->t('After you allow it, your login is sent to %host.', ['%host' => (string) parse_url($redirect, PHP_URL_HOST)]),
    ];
    if (ClientDocument::isLoopback($redirect)) {
      $items[] = $this->t('That is this computer: any program on it could be the one asking. Allow it only if you started this login yourself, just now.');
    }
    $form['mcp_tools_oauth_client'] = [
      '#theme' => 'item_list',
      '#items' => $items,
      '#weight' => -50,
      '#wrapper_attributes' => ['class' => ['messages', 'messages--warning']],
    ];
  }

}
