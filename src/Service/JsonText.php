<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

/**
 * Data as JSON text for a person or a log line, never an empty string.
 *
 * PHP's json_encode() gives FALSE for a value JSON cannot hold, such as
 * INF from the number 1e999, and the whole text was lost: the details of
 * an audit line, the arguments of the question before a destructive call.
 * Now the rest is written, and the text says what could not be.
 */
final class JsonText {

  /**
   * The data as JSON, with a note when part of it could not be written.
   */
  public static function of(array $data, int $flags = 0): string {
    $flags |= JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $json = json_encode($data, $flags);
    if ($json !== FALSE) {
      return $json;
    }
    $error = json_last_error_msg();
    return json_encode($data + ['not_written' => $error], $flags | JSON_PARTIAL_OUTPUT_ON_ERROR)
      ?: (string) json_encode(['not_written' => $error]);
  }

}
