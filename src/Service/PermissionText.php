<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

/**
 * A permission's title or description as plain text.
 *
 * Either may be a string, markup or a render array: core's filter module
 * describes each "use text format" permission with one (#prefix, #markup,
 * #suffix). Cast to a string it read "Array", with a PHP warning, on any
 * site with text formats.
 */
final class PermissionText {

  /**
   * The text without tags and entities.
   */
  public static function plain(mixed $text): string {
    return trim(html_entity_decode(strip_tags(self::words($text)), ENT_QUOTES | ENT_HTML5));
  }

  /**
   * The text of a string, markup or render array, tags left in.
   */
  private static function words(mixed $text): string {
    if (!is_array($text)) {
      return (string) $text;
    }
    $parts = [];
    foreach ($text as $key => $value) {
      $key = (string) $key;
      if (in_array($key, ['#prefix', '#markup', '#plain_text', '#suffix'], TRUE) || !str_starts_with($key, '#')) {
        $parts[] = self::words($value);
      }
    }
    return implode(' ', $parts);
  }

}
