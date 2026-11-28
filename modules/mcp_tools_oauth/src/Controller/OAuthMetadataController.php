<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Controller;

use CodeWheel\McpSecurity\Validation\IpValidator;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Url;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The two documents an MCP client reads to log in.
 *
 * RFC 9728 names this site as the endpoint's authorization server; RFC 8414
 * describes Simple OAuth's endpoints, which Simple OAuth itself does not.
 */
final class OAuthMetadataController implements ContainerInjectionInterface {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ?CimdClients $cimdClients = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('config.factory'), $container->get('mcp_tools_oauth.cimd_clients'));
  }

  /**
   * The site's base URL, without a trailing slash.
   */
  private static function base(): string {
    return rtrim(Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString(), '/');
  }

  /**
   * The scope names the site mapped, for scopes_supported.
   *
   * @return string[]
   *   The names.
   */
  private function scopes(): array {
    $mapped = (array) ($this->configFactory->get('mcp_tools_oauth.settings')->get('scopes') ?? []);
    // The scopes a client known by its document may ask for are named too:
    // such a client learns them here.
    $names = $this->cimdClients?->enabled() ? $this->cimdClients->scopes() : [];
    foreach ($mapped as $list) {
      foreach ((array) $list as $name) {
        $names[] = (string) $name;
      }
    }
    return array_values(array_unique($names));
  }

  /**
   * Whether the endpoint hides from this request.
   *
   * As the endpoint itself: while it is off, and from an address outside
   * its list. These documents name it, its server and its scopes.
   */
  private function hidden(Request $request): bool {
    $remote = $this->configFactory->get('mcp_tools_remote.settings');
    if (!$remote->get('enabled')) {
      return TRUE;
    }
    $allowed = array_values(array_filter(array_map('trim', array_map('strval', (array) ($remote->get('allowed_ips') ?? [])))));
    if ($allowed === []) {
      return FALSE;
    }
    $ip = $request->getClientIp();
    return $ip === NULL || !(new IpValidator($allowed))->isAllowed($ip);
  }

  /**
   * RFC 9728: the endpoint, and who logs a client in to it.
   */
  public function protectedResource(Request $request): JsonResponse {
    if ($this->hidden($request)) {
      throw new NotFoundHttpException();
    }
    return new JsonResponse([
      'resource' => Url::fromRoute('mcp_tools_remote.handle', [], ['absolute' => TRUE])->toString(),
      'authorization_servers' => [self::base()],
      'scopes_supported' => $this->scopes(),
      'bearer_methods_supported' => ['header'],
      'resource_name' => (string) $this->configFactory->get('mcp_tools_remote.settings')->get('server_name'),
    ]);
  }

  /**
   * RFC 8414: Simple OAuth's endpoints.
   */
  public function authorizationServer(Request $request): JsonResponse {
    if ($this->hidden($request)) {
      throw new NotFoundHttpException();
    }
    $absolute = static fn(string $route): string => Url::fromRoute($route, [], ['absolute' => TRUE])->toString();
    $cimd = (bool) $this->cimdClients?->enabled();
    return new JsonResponse([
      'issuer' => self::base(),
      'authorization_endpoint' => $absolute('oauth2_token.authorize'),
      'token_endpoint' => $absolute('oauth2_token.token'),
      'jwks_uri' => $absolute('simple_oauth.jwks'),
      'response_types_supported' => ['code'],
      'grant_types_supported' => ['authorization_code', 'refresh_token', 'client_credentials'],
      'code_challenge_methods_supported' => ['S256'],
      'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic', 'none'],
      'scopes_supported' => $this->scopes(),
      // Clients may name themselves by a client ID metadata document, and
      // the answer to a login then says who gave it (RFC 9207).
    ] + ($cimd ? [
      'client_id_metadata_document_supported' => TRUE,
      'authorization_response_iss_parameter_supported' => TRUE,
    ] : []));
  }

}
