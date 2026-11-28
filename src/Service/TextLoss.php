<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\filter\FilterFormatInterface;

/**
 * Says what a text format will not show of a text that was just stored.
 *
 * A format drops the tags and attributes it does not allow when the text is
 * shown, and a format the user may not use is replaced when it is stored.
 * Both came back as plain success: of fourteen kinds of text written to
 * Basic HTML, ten lost a tag or an attribute and no answer said so.
 * What another filter does (an image that is not there) is not looked at.
 */
final class TextLoss {

  /**
   * How many tags and attributes are named.
   */
  private const MOST = 8;

  /**
   * What is lost in these fields, as sentences; empty when nothing is.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The stored entity.
   * @param array<string, mixed> $given
   *   What the call gave, by field name as the entity has it.
   */
  public static function notice(FieldableEntityInterface $entity, array $given): string {
    $said = [];
    foreach ($given as $name => $value) {
      $name = (string) $name;
      $type = $entity->hasField($name) ? $entity->getFieldDefinition($name)->getType() : '';
      if (!in_array($type, ['text', 'text_long', 'text_with_summary'], TRUE)) {
        continue;
      }
      foreach ($entity->get($name) as $item) {
        $id = (string) $item->format;
        $asked = is_array($value) && is_string($value['format'] ?? NULL) ? $value['format'] : $id;
        if ($asked !== $id) {
          $said[] = "The text format '$asked' cannot be used here, so $name was stored as '$id'.";
        }
        $format = \Drupal::entityTypeManager()->hasDefinition('filter_format') ? \Drupal::entityTypeManager()->getStorage('filter_format')->load($id) : NULL;
        if ($format instanceof FilterFormatInterface && self::looksLikeMarkdown((string) $item->value) && !self::rendersMarkdown($format)) {
          $said[] = "$name looks like Markdown, which the text format '$id' shows as typed. Send HTML instead: <h2>, <strong>, <a href>, <ul><li>.";
        }
        $nowhere = self::leadsNowhere((string) $item->value);
        if ($nowhere !== []) {
          $said[] = "These lead nowhere in $name: " . implode(', ', array_slice($nowhere, 0, self::MOST)) . '. A reader gets a broken link or embed; mcp_content_embed_markup gives the markup of an item that is there.';
        }
        $hidden = $format instanceof FilterFormatInterface ? self::imagesNotShown((string) $item->value, $format) : [];
        if ($hidden !== []) {
          $said[] = "The text format '$id' shows only images that are files of this site, so these show as an error mark in $name: " . implode(', ', array_slice($hidden, 0, self::MOST)) . '. Put the image on the site first (mcp_upload_file, or mcp_fetch_remote_image for one on the web) and use its URL.';
        }
        $lost = $format instanceof FilterFormatInterface ? self::lost((string) $item->value, $format) : [];
        if ($lost !== []) {
          $more = count($lost) - self::MOST;
          $said[] = "The text format '$id' does not let these through in $name: " . implode(', ', array_slice($lost, 0, self::MOST)) . ($more > 0 ? " and $more more" : '') . '. The text is stored as given; a reader does not get them.';
        }
      }
    }
    return implode(' ', array_unique($said));
  }

  /**
   * The tags and attributes of a text that a format does not allow.
   *
   * @return string[]
   *   Such as "<table>" and "class on <p>".
   */
  private static function lost(string $text, FilterFormatInterface $format): array {
    if (!str_contains($text, '<')) {
      return [];
    }
    $restrictions = $format->getHtmlRestrictions();
    if ($restrictions === FALSE || !isset($restrictions['allowed'])) {
      return [];
    }
    $allowed = $restrictions['allowed'];
    $everywhere = is_array($allowed['*'] ?? NULL) ? $allowed['*'] : [];
    $lost = [];
    $body = Html::load($text)->getElementsByTagName('body')->item(0);
    foreach ($body?->getElementsByTagName('*') ?? [] as $element) {
      $tag = strtolower($element->nodeName);
      if (!array_key_exists($tag, $allowed)) {
        // The parser adds a table's body by itself.
        if ($tag !== 'tbody' || stripos($text, '<tbody') !== FALSE) {
          $lost["<$tag>"] = "<$tag>";
        }
        continue;
      }
      foreach ($element->attributes ?? [] as $attribute) {
        $name = strtolower($attribute->nodeName);
        if (!self::allows($allowed[$tag], $name) && !self::allows($everywhere, $name) || ($everywhere[$name] ?? NULL) === FALSE) {
          $lost["$name on <$tag>"] = "$name on <$tag>";
        }
      }
    }
    return array_values($lost);
  }

  /**
   * Whether a text reads as Markdown and not as HTML.
   *
   * A heading, bold, a link or two list lines, in a text with no HTML
   * block: one dash or star alone is plain writing.
   */
  private static function looksLikeMarkdown(string $text): bool {
    if (preg_match('/<(p|h[1-6]|ul|ol|li|div|br|table|blockquote)\b/i', $text)) {
      return FALSE;
    }
    return (bool) preg_match('/^#{1,6} \S|\*\*[^*\n]+\*\*|\[[^\]\n]+\]\((https?:\/\/|\/)[^)\s]+\)|^```|(^[ \t]*[-*] \S[^\n]*\n){2}/m', $text);
  }

  /**
   * Whether a format has a filter that turns Markdown into HTML.
   */
  private static function rendersMarkdown(FilterFormatInterface $format): bool {
    foreach ($format->filters() as $id => $filter) {
      if ($filter->status && (str_contains((string) $id, 'markdown') || str_contains((string) $id, 'commonmark'))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The images "Restrict images to this site" puts an error mark for.
   *
   * The format's own filter is run on the text, so it is Drupal's rule.
   */
  private static function imagesNotShown(string $text, FilterFormatInterface $format): array {
    if (stripos($text, '<img') === FALSE || !$format->filters()->has('filter_html_image_secure') || !$format->filters('filter_html_image_secure')->status) {
      return [];
    }
    $sources = static function (string $html): array {
      $found = [];
      foreach (Html::load($html)->getElementsByTagName('img') as $image) {
        $found[] = (string) $image->getAttribute('src');
      }
      return $found;
    };
    $before = $sources($text);
    $after = $sources((string) $format->filters('filter_html_image_secure')->process($text, \Drupal::languageManager()->getCurrentLanguage()->getId())->getProcessedText());
    $hidden = [];
    foreach ($before as $i => $src) {
      if (($after[$i] ?? NULL) !== $src) {
        $hidden[] = $src;
      }
    }
    return array_values(array_unique($hidden));
  }

  /**
   * Media embeds and links to content in a text whose item is not there.
   *
   * A wrong uuid in <drupal-media>, or a link to /node/N or /media/N that
   * is not on the site, shows as a broken embed or link.
   */
  private static function leadsNowhere(string $text): array {
    if (!str_contains($text, 'drupal-media') && !preg_match('#href="/(node|media)/\d+#', $text)) {
      return [];
    }
    $manager = \Drupal::entityTypeManager();
    $nowhere = [];
    $document = Html::load($text);
    if ($manager->hasDefinition('media')) {
      foreach ($document->getElementsByTagName('drupal-media') as $embed) {
        $uuid = (string) $embed->getAttribute('data-entity-uuid');
        if ($uuid === '' || $manager->getStorage('media')->loadByProperties(['uuid' => $uuid]) === []) {
          $nowhere[] = "the media $uuid (not on this site)";
        }
      }
    }
    foreach ($document->getElementsByTagName('a') as $link) {
      if (preg_match('#^/(node|media)/(\d+)(?:[/?\#]|$)#', (string) $link->getAttribute('href'), $m) && $manager->hasDefinition($m[1]) && $manager->getStorage($m[1])->load($m[2]) === NULL) {
        $nowhere[] = "/{$m[1]}/{$m[2]} (no such " . ($m[1] === 'node' ? 'content' : 'media') . ')';
      }
    }
    return array_values(array_unique($nowhere));
  }

  /**
   * Whether a tag's rule lets an attribute through (its values not looked at).
   */
  private static function allows(mixed $rule, string $attribute): bool {
    if (!is_array($rule)) {
      return $rule === TRUE;
    }
    foreach ($rule as $name => $values) {
      if ($values !== FALSE && ($name === $attribute || (str_ends_with((string) $name, '*') && str_starts_with($attribute, rtrim((string) $name, '*'))))) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
