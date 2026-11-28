<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Field\FieldTypePluginManagerInterface;

/**
 * Whether the site has the field type text_with_summary to build on.
 *
 * Drupal 11.5 moved the type to a core module of its own name and left a
 * deprecated copy in the text module, which Drupal 12 removes. So on 11.5
 * the type is "there" on every site, also where the new module is not
 * enabled; a field built on the copy has no schema for its settings, and
 * no field type once the site is on Drupal 12. Where the copy is all there
 * is, a body is a long formatted text, as on Drupal 12 without the module
 * (seen in a trial on 11.5.0-beta1, 2026-11-28).
 */
final class SummaryType {

  /**
   * TRUE where a new text_with_summary field is safe to make.
   */
  public static function usable(FieldTypePluginManagerInterface $types): bool {
    if (!$types->hasDefinition('text_with_summary')) {
      return FALSE;
    }
    $provider = (string) ($types->getDefinition('text_with_summary')['provider'] ?? '');
    return !($provider === 'text' && version_compare(\Drupal::VERSION, '11.5', '>='));
  }

}
