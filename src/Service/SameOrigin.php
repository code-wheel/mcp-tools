<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

/**
 * Whether a browser's Origin names the site a request was sent to.
 *
 * Host and port, as in the Host header the browser sent: a page on another
 * port of this host is another site, and a browser sends this site's
 * cookies to it too. The scheme is not compared: behind a TLS proxy that
 * Drupal is not told of, it sees http where the browser sent https. A
 * default port (80, 443) counts as none, as browsers write it.
 */
final class SameOrigin {

  /**
   * Whether the Origin is the site of this Host header.
   */
  public static function is(string $origin, string $hostHeader): bool {
    $host = strtolower((string) parse_url(trim($origin), PHP_URL_HOST));
    $hostHeader = strtolower(trim($hostHeader));
    if ($host === '' || $hostHeader === '') {
      return FALSE;
    }
    $scheme = strtolower((string) parse_url(trim($origin), PHP_URL_SCHEME));
    $port = parse_url(trim($origin), PHP_URL_PORT);
    $default = $scheme === 'https' ? 443 : 80;
    $authority = $host . ($port !== NULL && $port !== FALSE && (int) $port !== $default ? ':' . $port : '');
    foreach ([':80', ':443'] as $suffix) {
      if (str_ends_with($hostHeader, $suffix)) {
        $hostHeader = substr($hostHeader, 0, -strlen($suffix));
      }
    }
    return $authority === $hostHeader;
  }

}
