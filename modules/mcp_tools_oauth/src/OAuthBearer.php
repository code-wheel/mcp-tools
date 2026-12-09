<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth;

use Drupal\Core\Authentication\AuthenticationProviderInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Url;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;
use Drupal\mcp_tools_remote\Service\BearerAuthInterface;
use Drupal\mcp_tools_remote\Service\BearerGrant;
use Drupal\simple_oauth\Authentication\TokenAuthUserInterface;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A Simple OAuth access token as a login to the HTTP endpoint.
 *
 * Simple OAuth checks the token and gives its user, with the permissions
 * the token's scopes let it have: Drupal's own rules for that user, cut to
 * the scopes. MCP Tools' scopes come from a mapping the site sets: a token
 * always reads; write and admin only through a scope the site named.
 */
final class OAuthBearer implements BearerAuthInterface {

  public function __construct(
    private readonly AuthenticationProviderInterface $provider,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ?CimdClients $cimdClients = NULL,
    private readonly ?Oauth2ScopeProviderInterface $scopeProvider = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function authenticate(Request $request): ?BearerGrant {
    try {
      $account = $this->provider->authenticate($request);
    }
    catch (\Throwable) {
      // A token Simple OAuth does not take: not logged in.
      return NULL;
    }
    if (!$account instanceof TokenAuthUserInterface || !$account->isAuthenticated()) {
      return NULL;
    }
    // getConsumer() is deprecated in simple_oauth 6.1.5; getClient() is the
    // way from there.
    $client = (string) (method_exists($account, 'getClient') ? $account->getClient()->getIdentifier() : $account->getConsumer()->getClientId());
    // Simple OAuth does not bind a token to the server it is for: a token
    // another app of the site got works only for the clients named here.
    $settings = $this->configFactory->get('mcp_tools_oauth.settings');
    // A client made from its client ID document counts as named while the
    // site still takes documents from its host: the site named the host.
    if (!in_array($client, (array) ($settings->get('clients') ?? []), TRUE) && !$this->cimdClients?->isManaged($client)) {
      return NULL;
    }
    $names = [];
    // A token a user authorized gets what a scope grants only where the
    // user has it: a role they hold, a permission they have (Simple
    // OAuth's rule). A scope that gives this user nothing gives no MCP
    // Tools scope either. A client credentials token gets its scopes in
    // full, so they count.
    $authorizer = $account->getToken()->get('auth_user_id')->entity;
    foreach ($account->getToken()->get('scopes')->getScopes() as $scope) {
      if ($authorizer instanceof UserInterface && !$this->givesSomething($scope, $authorizer)) {
        continue;
      }
      $names[] = (string) $scope->getName();
    }
    $mapped = (array) ($settings->get('scopes') ?? []);
    $scopes = ['read'];
    foreach (['write', 'admin'] as $ours) {
      if (array_intersect($names, (array) ($mapped[$ours] ?? [])) !== []) {
        $scopes[] = $ours;
      }
    }
    return new BearerGrant($account, $scopes, $client);
  }

  /**
   * Whether a scope gives this user anything.
   *
   * A role they hold, or else a permission they have.
   */
  private function givesSomething(Oauth2ScopeInterface $scope, UserInterface $user): bool {
    if ($this->scopeProvider === NULL) {
      return TRUE;
    }
    // Without "authenticated" and "anonymous", which Simple OAuth counts
    // with a role scope's role and every user holds.
    $roles = $this->scopeProvider->getRoles($scope, TRUE);
    if ($roles !== []) {
      return array_intersect($roles, $user->getRoles()) !== [];
    }
    foreach ($this->scopeProvider->getPermissions($scope) as $permission) {
      if ($user->hasPermission((string) $permission)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function challenge(Request $request): string {
    $metadata = Url::fromRoute('mcp_tools_oauth.protected_resource', [], ['absolute' => TRUE])->toString();
    $challenge = 'Bearer realm="mcp_tools_remote", resource_metadata="' . $metadata . '"';
    // The scopes to ask for (MCP's authorization spec: a client asks for
    // these before it falls back to scopes_supported). Only names a quoted
    // string can carry as they are (RFC 6749 scope-token).
    $names = array_filter(
      ScopeNames::supported($this->configFactory, $this->cimdClients),
      static fn(string $name): bool => preg_match('/^[\x21\x23-\x5B\x5D-\x7E]+$/', $name) === 1,
    );
    if ($names !== []) {
      $challenge .= ', scope="' . implode(' ', $names) . '"';
    }
    return $challenge;
  }

}
