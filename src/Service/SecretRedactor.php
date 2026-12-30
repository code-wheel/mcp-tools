<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

/**
 * Takes secrets out of data a tool gives back or a log line keeps.
 *
 * One list of what counts as a secret, for every place: get_config had
 * one, the config diff had none, the tool log had none.
 */
final class SecretRedactor {

  /**
   * What a secret's key contains.
   */
  private const SENSITIVE = [
    'password', 'pass', 'secret', 'token', 'key', 'credential', 'api_key',
    'apikey', 'client_secret', 'private', 'salt', 'pwd', 'authorization',
    'bearer', 'dsn', 'creds',
  ];

  /**
   * Keys that contain one of those words and are not secrets.
   */
  private const NOT_SECRET = ['langcode', 'keys', 'primary_key', 'sort_key', 'pass_through', 'updated_keys'];

  /**
   * How deep opened data is kept.
   */
  private const DEPTH = 64;

  /**
   * The redacted text.
   */
  public const REDACTED = '[REDACTED]';

  /**
   * Whether a key names a secret.
   */
  public static function isSensitiveKey(string|int $key): bool {
    $key = strtolower((string) $key);
    if (in_array($key, self::NOT_SECRET, TRUE)) {
      return FALSE;
    }
    foreach (self::SENSITIVE as $word) {
      if (str_contains($key, $word)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether any part of a dotted path names a secret.
   */
  public static function isSensitivePath(string $path): bool {
    foreach (explode('.', $path) as $part) {
      if (self::isSensitiveKey($part)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The same, and JSON text is looked into like the list or map it is.
   */
  public static function redactOpened(array $data): array {
    // Deeper than this is cut: a log line must stay one that can be written.
    $opened = static function (mixed $value, int $depth) use (&$opened): mixed {
      if ($depth > self::DEPTH) {
        return '[nested too deep]';
      }
      if (is_string($value) && preg_match('/^\s*[\[{]/', $value)) {
        $decoded = json_decode($value, TRUE);
        $value = is_array($decoded) ? $decoded : $value;
      }
      if (!is_array($value)) {
        return $value;
      }
      foreach ($value as $key => $item) {
        $value[$key] = $opened($item, $depth + 1);
      }
      return $value;
    };
    return self::redact($opened($data, 0));
  }

  /**
   * The data with every value under a secret's key replaced, at any depth.
   */
  public static function redact(array $data): array {
    foreach ($data as $key => $value) {
      if (self::isSensitiveKey($key)) {
        $data[$key] = self::REDACTED;
      }
      elseif (is_array($value)) {
        $data[$key] = self::redact($value);
      }
      elseif (is_string($value)) {
        $data[$key] = self::redactText($value);
      }
    }
    return $data;
  }

  /**
   * A text with the secrets of an address or a header in it redacted.
   *
   * Scheme://user:password@host, the user may be empty, and the password
   * may hold an @ or a / (DSNs often do): up to the last @ of the word. A
   * secret in the query of an address (?api_key=...), by the name it has.
   * What follows "Authorization: Bearer" or "Basic".
   */
  public static function redactText(string $text): string {
    if (str_contains($text, '=')) {
      $text = preg_replace_callback('#([?&;])([\w.\[\]-]{1,64})=([^&\s"\'<>\#;]+)#',
        static fn(array $m): string => self::isSensitiveKey($m[2]) ? $m[1] . $m[2] . '=' . self::REDACTED : $m[0], $text) ?? $text;
    }
    if (stripos($text, 'authorization') !== FALSE) {
      $text = preg_replace('#(authorization["\']?\s*[:=]\s*["\']?(?:bearer|basic|token)\s+)[^\s"\',;]+#i', '$1' . self::REDACTED, $text) ?? $text;
    }
    if (!str_contains($text, '@') || !str_contains($text, '://')) {
      return $text;
    }
    return preg_replace('#(\b[a-z][a-z0-9+.-]*://[^/\s:@]*:)\S{0,256}@#i', '$1' . self::REDACTED . '@', $text) ?? $text;
  }

}
