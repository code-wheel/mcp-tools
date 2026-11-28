<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Cimd;

/**
 * The rules for a client ID metadata document, and for its address.
 *
 * A client that nobody registered names itself by the https address of a
 * JSON document about it (draft-ietf-oauth-client-id-metadata-document,
 * which MCP 2026-07-28 names in place of dynamic client registration).
 * These are the rules of the draft (-03) and of the MCP specification for
 * what the authorization server may take. Only public clients: the login
 * is the authorization code flow with PKCE, with no secret.
 */
final class ClientDocument {

  /**
   * The grant types such a client may have here.
   */
  public const GRANTS = ['authorization_code', 'refresh_token'];

  /**
   * The longest client ID and redirect address the client record holds.
   */
  private const MAX_LENGTH = 255;

  /**
   * Why an address cannot be a client ID, or NULL when it can.
   *
   * Section 3 of the draft. The address is compared as it is written: it is
   * not normalized here, so only an address that needs no normalizing is
   * taken.
   */
  public static function urlProblem(string $clientId): ?string {
    if (strlen($clientId) > self::MAX_LENGTH) {
      return 'it is longer than ' . self::MAX_LENGTH . ' characters';
    }
    if (preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $clientId)) {
      return 'it holds a space, a control character or a backslash';
    }
    $parts = parse_url($clientId);
    if ($parts === FALSE || ($parts['scheme'] ?? '') !== 'https' || !str_starts_with($clientId, 'https://')) {
      return 'it is not an https address';
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
      return 'it holds a user name or a password';
    }
    if (isset($parts['fragment']) || str_contains($clientId, '#')) {
      return 'it holds a fragment';
    }
    $host = (string) ($parts['host'] ?? '');
    if ($host === '' || $host !== strtolower($host) || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== FALSE || !str_contains($host, '.')) {
      return 'its host is not a lower-case domain name';
    }
    $path = (string) ($parts['path'] ?? '');
    if ($path === '' || $path === '/') {
      return 'it has no path';
    }
    foreach (explode('/', $path) as $segment) {
      if (in_array(strtolower(rawurldecode($segment)), ['.', '..'], TRUE)) {
        return 'its path holds a dot segment';
      }
    }
    return NULL;
  }

  /**
   * Why a document cannot be taken for this client ID, or NULL when it can.
   *
   * @param array $document
   *   The decoded JSON.
   * @param string $clientId
   *   The address it was fetched from.
   * @param string[] $own
   *   Addresses of this site that are not a client: its issuer, its
   *   endpoint (section 10.1 of the draft).
   */
  public static function problem(array $document, string $clientId, array $own = []): ?string {
    if (array_is_list($document) && $document !== []) {
      return 'the document is a list, not an object';
    }
    if (($document['client_id'] ?? NULL) !== $clientId) {
      return 'its client_id is not the address it was fetched from';
    }
    if (in_array($clientId, $own, TRUE)) {
      return 'the client ID is an address of this site';
    }
    $name = $document['client_name'] ?? NULL;
    if (!is_string($name) || trim($name) === '') {
      return 'it has no client_name';
    }
    foreach (['client_secret', 'client_secret_expires_at'] as $never) {
      if (array_key_exists($never, $document)) {
        return "it holds $never, which such a document must not";
      }
    }
    // Public clients only. Without a word on it the method is none (the
    // draft takes away RFC 7591's default of a shared secret).
    $methods = [];
    foreach (['token_endpoint_auth_methods_supported', 'token_endpoint_auth_method'] as $key) {
      if (array_key_exists($key, $document)) {
        $methods = array_merge($methods, (array) $document[$key]);
      }
    }
    foreach ($methods as $method) {
      if (!is_string($method) || str_starts_with($method, 'client_secret')) {
        return 'it names a login with a shared secret, which such a document must not';
      }
    }
    if ($methods !== [] && !in_array('none', $methods, TRUE)) {
      return 'it asks for a client login this site does not have for such clients (only "none": a public client with PKCE)';
    }
    if (self::grants($document) === []) {
      return 'none of its grant_types is one this site gives such a client (authorization_code, refresh_token)';
    }
    $responses = $document['response_types'] ?? ['code'];
    if (!is_array($responses) || !in_array('code', $responses, TRUE)) {
      return 'its response_types do not hold "code"';
    }
    $redirects = $document['redirect_uris'] ?? NULL;
    if (!is_array($redirects) || $redirects === [] || !array_is_list($redirects) || count($redirects) > 20) {
      return 'it has no redirect_uris (a list of 1 to 20 addresses)';
    }
    foreach ($redirects as $redirect) {
      if (($why = self::redirectProblem($redirect)) !== NULL) {
        return 'a redirect address ' . $why;
      }
    }
    return NULL;
  }

  /**
   * The grant types of the document that this site gives such a client.
   *
   * @return string[]
   *   Grant type names. RFC 7591: without a word, authorization_code.
   */
  public static function grants(array $document): array {
    $asked = $document['grant_types'] ?? ['authorization_code'];
    $grants = array_values(array_intersect(self::GRANTS, is_array($asked) ? $asked : []));
    // A refresh token alone logs nobody in.
    return in_array('authorization_code', $grants, TRUE) ? $grants : [];
  }

  /**
   * Whether a redirect address goes to this computer and not to a site.
   */
  public static function isLoopback(string $redirect): bool {
    $host = strtolower(trim((string) parse_url($redirect, PHP_URL_HOST), '[]'));
    return in_array($host, ['localhost', '127.0.0.1', '::1'], TRUE);
  }

  /**
   * Why a redirect address is not taken, or NULL when it is.
   *
   * MCP: every redirect address is https, or localhost.
   */
  private static function redirectProblem(mixed $redirect): ?string {
    if (!is_string($redirect) || $redirect === '' || strlen($redirect) > self::MAX_LENGTH) {
      return 'is not a text of at most ' . self::MAX_LENGTH . ' characters';
    }
    if (preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $redirect) || str_contains($redirect, '#')) {
      return 'holds a space, a control character, a backslash or a fragment';
    }
    $scheme = strtolower((string) parse_url($redirect, PHP_URL_SCHEME));
    if ((string) parse_url($redirect, PHP_URL_HOST) === '') {
      return 'has no host';
    }
    if ($scheme === 'https' || ($scheme === 'http' && self::isLoopback($redirect))) {
      return NULL;
    }
    return 'is neither https nor on localhost';
  }

}
