<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Cimd;

use Drupal\mcp_tools\Service\PublicAddress;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Fetches a client ID metadata document, with care.
 *
 * Anybody can send the login page a client ID, so anybody can make this
 * site fetch. The fetch goes only to a public address (the name is looked
 * up once, checked, and that address is the one asked: no second lookup
 * in between), follows no redirect, sends no cookie, reads a few kilobytes
 * at most and gives up after a few seconds (sections 6 and 10.7 of the
 * draft). Which hosts are asked at all is the site's list, checked before.
 */
class DocumentFetcher {

  /**
   * The most that is read. The draft recommends 5 kilobytes.
   */
  public const MAX_BYTES = 5120;

  /**
   * The bounds of how long a document is kept, and the time without a word.
   */
  private const TTL_MIN = 300;
  private const TTL_MAX = 86400;
  private const TTL_DEFAULT = 3600;

  public function __construct(
    protected ClientInterface $httpClient,
  ) {}

  /**
   * The IPv4 addresses of a host name.
   *
   * @return string[]
   *   The addresses; none when the name is unknown.
   */
  protected function addresses(string $host): array {
    return gethostbynamel($host) ?: [];
  }

  /**
   * Fetches the document at a client ID address.
   *
   * @return array
   *   ['document' => array, 'ttl' => seconds], or ['error' => why,
   *   'transient' => whether a later try may work].
   */
  public function fetch(string $url): array {
    if (!defined('CURLOPT_RESOLVE')) {
      // Without it the address that was checked cannot be made the one
      // that is asked.
      return ['error' => 'PHP has no curl extension, which this fetch needs', 'transient' => TRUE];
    }
    $host = (string) parse_url($url, PHP_URL_HOST);
    $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
    $addresses = $this->addresses($host);
    if ($addresses === []) {
      return ['error' => "the host $host was not found", 'transient' => TRUE];
    }
    foreach ($addresses as $address) {
      if (!PublicAddress::is($address)) {
        return ['error' => "the host $host has an address that is not a public one ($address)", 'transient' => FALSE];
      }
    }
    $read = 0;
    $options = [
      'headers' => [
        'Accept' => 'application/json',
        'User-Agent' => 'Drupal MCP Tools OAuth (client ID metadata document)',
      ],
      'allow_redirects' => FALSE,
      'http_errors' => FALSE,
      'cookies' => FALSE,
      'timeout' => 5,
      'connect_timeout' => 3,
      'curl' => [
        CURLOPT_RESOLVE => ["$host:$port:{$addresses[0]}"],
        CURLOPT_MAXFILESIZE => self::MAX_BYTES,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
      ],
      // Stops a transfer that is larger than what is read.
      'progress' => static function ($total, $downloaded) use (&$read): void {
        $read = (int) $downloaded;
        if ($downloaded > self::MAX_BYTES) {
          throw new \LengthException('too large');
        }
      },
    ];
    try {
      $response = $this->httpClient->request('GET', $url, $options);
    }
    catch (GuzzleException | \LengthException $e) {
      // The transfer is stopped at the limit by curl itself (error 63);
      // the progress line above is for a curl that does not.
      $curl = $e instanceof RequestException ? (int) ($e->getHandlerContext()['errno'] ?? 0) : 0;
      if ($curl === CURLE_FILESIZE_EXCEEDED || $read > self::MAX_BYTES || $e instanceof \LengthException || $e->getPrevious() instanceof \LengthException) {
        return ['error' => 'the document is larger than ' . self::MAX_BYTES . ' bytes', 'transient' => FALSE];
      }
      return ['error' => 'the document could not be fetched', 'transient' => TRUE];
    }
    $status = $response->getStatusCode();
    if ($status !== 200) {
      // A redirect is not followed, and anything but 200 is an error.
      return ['error' => "the answer was HTTP $status, not 200", 'transient' => $status >= 500 || $status === 429];
    }
    $body = $response->getBody()->read(self::MAX_BYTES + 1);
    if (strlen($body) > self::MAX_BYTES) {
      return ['error' => 'the document is larger than ' . self::MAX_BYTES . ' bytes', 'transient' => FALSE];
    }
    $document = json_decode($body, TRUE);
    if (!is_array($document)) {
      return ['error' => 'the document is not a JSON object', 'transient' => FALSE];
    }
    return ['document' => $document, 'ttl' => self::ttl($response->getHeaderLine('Cache-Control'))];
  }

  /**
   * How long the document is kept, from its Cache-Control header.
   */
  private static function ttl(string $cacheControl): int {
    if (preg_match('/\b(no-store|no-cache)\b/i', $cacheControl)) {
      return self::TTL_MIN;
    }
    if (preg_match('/\bmax-age\s*=\s*"?(\d+)/i', $cacheControl, $found)) {
      return max(self::TTL_MIN, min(self::TTL_MAX, (int) $found[1]));
    }
    return self::TTL_DEFAULT;
  }

}
