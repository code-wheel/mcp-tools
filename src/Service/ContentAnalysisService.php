<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;

/**
 * Service for analyzing content.
 */
class ContentAnalysisService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ?LanguageManagerInterface $languageManager = NULL,
    protected ?TransliterationInterface $transliteration = NULL,
  ) {}

  /**
   * Get list of content types with field information.
   *
   * @param string|null $field
   *   Only the types that have this field (its machine name, with or
   *   without "field_"). On a site with many types the whole list is long:
   *   asked which types have a field, a model read it four times and then
   *   asked for each type on its own.
   *
   * @return array
   *   Array of content types.
   */
  public function getContentTypes(?string $field = NULL): array {
    $wanted = $field === NULL || $field === '' ? NULL : [$field, 'field_' . preg_replace('/^field_/', '', $field)];
    $nodeTypes = $this->entityTypeManager
      ->getStorage('node_type')
      ->loadMultiple();

    $types = [];
    foreach ($nodeTypes as $type) {
      $fields = $this->entityFieldManager->getFieldDefinitions('node', $type->id());

      $customFields = [];
      foreach ($fields as $name => $definition) {
        // Skip base fields.
        if ($definition->getFieldStorageDefinition()->isBaseField()) {
          continue;
        }
        $customFields[] = [
          'name' => $name,
          'label' => $definition->getLabel(),
          'type' => $definition->getType(),
          'required' => $definition->isRequired(),
        ];
      }
      if ($wanted !== NULL && array_intersect($wanted, array_column($customFields, 'name')) === []) {
        continue;
      }

      $types[] = [
        'id' => $type->id(),
        'label' => $type->label(),
        'description' => $type->getDescription(),
        'field_count' => count($customFields),
        // The content the user may see: with access checked, as search is,
        // and by status as node access decides it (EntityAccess).
        'content_count' => $this->visibleCount($type->id()),
        'fields' => $customFields,
      ];
    }

    return [
      'total_types' => count($types),
      'types' => $types,
    ];
  }

  /**
   * Get recently created or updated content.
   *
   * @param int $limit
   *   Maximum items to return.
   * @param string|null $type
   *   Filter by content type.
   * @param string $sort
   *   Sort by 'created' or 'changed'.
   * @param bool|null $published
   *   TRUE for published content only, FALSE for unpublished only.
   *
   * @return array
   *   Array of recent content, with how many match in all.
   */
  public function getRecentContent(int $limit = 20, ?string $type = NULL, string $sort = 'changed', ?bool $published = NULL): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $filter = static function ($query) use ($type, $published) {
      $query->accessCheck(TRUE);
      // Drafts only for who may see them (EntityAccess): every draft's
      // title, author and dates were listed.
      EntityAccess::onlyVisibleNodes($query);
      if ($type !== NULL) {
        $query->condition('type', $type);
      }
      if ($published !== NULL) {
        $query->condition('status', $published ? 1 : 0);
      }
      return $query;
    };
    // How many match in all, not only how many come back: asked how many
    // articles are published, a model took "total" (the items returned)
    // for the answer, and could not filter by status at all.
    $matching = (int) $filter($storage->getQuery())->count()->execute();
    $nids = $filter($storage->getQuery())->sort($sort, 'DESC')->range(0, $limit)->execute();

    if (empty($nids)) {
      return [
        'total' => 0,
        'matching' => $matching,
        'content' => [],
      ];
    }

    $nodes = array_filter($storage->loadMultiple($nids), static fn($node): bool => EntityAccess::denied($node, 'view') === NULL);
    $content = [];

    // On a site with more than one language each item says its own and
    // its translations; a site with one is not told.
    $languages = $this->languageManager?->isMultilingual() ?? FALSE;
    foreach ($nodes as $node) {
      $content[] = [
        'id' => $node->id(),
        'uuid' => $node->uuid(),
        'title' => $node->getTitle(),
        'type' => $node->bundle(),
        'status' => $node->isPublished() ? 'published' : 'unpublished',
        'created' => date('Y-m-d H:i:s', (int) $node->getCreatedTime()),
        'changed' => date('Y-m-d H:i:s', (int) $node->getChangedTime()),
        'author' => $node->getOwner()?->getDisplayName() ?? 'Unknown',
        'url' => $node->toUrl()->toString(),
      ] + ($languages ? [
        'language' => $node->language()->getId(),
        'translations' => array_values(array_diff(array_keys($node->getTranslationLanguages()), [$node->language()->getId()])),
      ] : []);
    }

    return [
      'total' => count($content),
      'matching' => $matching,
      'sorted_by' => $sort,
      'content' => $content,
    ];
  }

  /**
   * Search content by text.
   *
   * @param string $query
   *   Search query.
   * @param int $limit
   *   Maximum results.
   * @param string|null $type
   *   Filter by content type.
   *
   * @return array
   *   Search results.
   */
  public function searchContent(string $query, int $limit = 20, ?string $type = NULL): array {
    if (strlen($query) < 3) {
      return [
        'error' => 'Search query must be at least 3 characters.',
        'results' => [],
      ];
    }

    $storage = $this->entityTypeManager->getStorage('node');
    $matching = function () use ($storage, $query, $type) {
      $entityQuery = $storage->getQuery()
        ->accessCheck(TRUE)
        // CONTAINS escapes "_" and "%", which LIKE took as wildcards: the
        // total counted titles the search did not show.
        ->condition('title', $query, 'CONTAINS');
      if ($type !== NULL) {
        $entityQuery->condition('type', $type);
      }
      // Drafts only for who may see them (EntityAccess).
      EntityAccess::onlyVisibleNodes($entityQuery);
      return $entityQuery;
    };

    $nids = $matching()->sort('changed', 'DESC')->range(0, $limit)->execute();

    if (empty($nids)) {
      return [
        'query' => $query,
        'total' => 0,
        'results' => [],
      ];
    }

    $nodes = $storage->loadMultiple($nids);
    $results = [];

    foreach ($nodes as $node) {
      // The match can be in any language version. A match in the French
      // title was shown with the title and the address of the source
      // language, so the result did not contain what was searched for.
      // Only a version the user may see, as each language has its own
      // status (EntityAccess): a match in an unpublished French title was
      // shown.
      // The database matches without regard to accents (MySQL's general
      // collations): "cafe" found "Café", which a literal compare did not,
      // and the node was dropped (review of the audit fixes).
      $plain = fn(string $text): string => mb_strtolower($this->transliteration?->transliterate($text) ?? $text);
      $fits = function (object $version) use ($query, $plain): bool {
        $title = (string) $version->getTitle();
        $matches = mb_stripos($title, $query) !== FALSE || str_contains($plain($title), $plain($query));
        return $matches && EntityAccess::denied($version, 'view') === NULL;
      };
      // The source first; the other languages only when it does not fit.
      $shown = $fits($node) ? $node : NULL;
      if ($shown === NULL) {
        foreach (array_keys($node->getTranslationLanguages(FALSE)) as $langcode) {
          $translation = $node->getTranslation($langcode);
          if ($fits($translation)) {
            $shown = $translation;
            break;
          }
        }
      }
      if ($shown === NULL) {
        continue;
      }
      $results[] = [
        'id' => $node->id(),
        'uuid' => $node->uuid(),
        'title' => $shown->getTitle(),
        'type' => $node->bundle(),
        'language' => $shown->language()?->getId(),
        'status' => $shown->isPublished() ? 'published' : 'unpublished',
        'changed' => date('Y-m-d H:i:s', (int) $shown->getChangedTime()),
        'url' => $shown->toUrl()->toString(),
      ];
    }

    // All that match, not the ones shown: a model read "total": 20 of 50
    // as all there were.
    return [
      'query' => $query,
      'total' => (int) $matching()->count()->execute(),
      'results' => $results,
    ];
  }

  /**
   * Get content by ID.
   *
   * @param int $id
   *   Node ID.
   *
   * @return array
   *   Content data or error.
   */
  public function getContentById(int $id): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $node = $storage->load($id);

    if (!$node) {
      return [
        'error' => "Content with ID $id not found.",
      ];
    }

    // Get field values.
    $fields = [];
    $fieldDefinitions = $this->entityFieldManager->getFieldDefinitions('node', $node->bundle());

    foreach ($fieldDefinitions as $name => $definition) {
      if ($definition->getFieldStorageDefinition()->isBaseField()) {
        continue;
      }

      $value = $node->get($name)->getValue();
      $fields[$name] = [
        'label' => (string) $definition->getLabel(),
        'type' => $definition->getType(),
        'value' => $this->simplifyFieldValue($value, $definition->getType()),
      ];
    }

    return [
      'id' => $node->id(),
      'uuid' => $node->uuid(),
      'title' => $node->getTitle(),
      'type' => $node->bundle(),
      'status' => $node->isPublished() ? 'published' : 'unpublished',
      'created' => date('Y-m-d H:i:s', (int) $node->getCreatedTime()),
      'changed' => date('Y-m-d H:i:s', (int) $node->getChangedTime()),
      'author' => $node->getOwner()?->getDisplayName() ?? 'Unknown',
      'url' => $node->toUrl()->toString(),
      'fields' => $fields,
    ];
  }

  /**
   * Simplify field values for output.
   *
   * @param array $value
   *   Raw field value.
   * @param string $type
   *   Field type.
   *
   * @return mixed
   *   Simplified value.
   */
  protected function simplifyFieldValue(array $value, string $type): mixed {
    if (empty($value)) {
      return NULL;
    }

    // Handle common field types.
    return match ($type) {
      'string', 'string_long' => $value[0]['value'] ?? NULL,
      'text', 'text_long', 'text_with_summary' => $value[0]['value'] ?? NULL,
      'boolean' => (bool) ($value[0]['value'] ?? FALSE),
      'integer', 'decimal', 'float' => $value[0]['value'] ?? NULL,
      'entity_reference' => array_column($value, 'target_id'),
      'image', 'file' => array_column($value, 'target_id'),
      'link' => array_map(fn($v) => ['uri' => $v['uri'] ?? '', 'title' => $v['title'] ?? ''], $value),
      'datetime' => $value[0]['value'] ?? NULL,
      default => $value,
    };
  }

  /**
   * How many nodes of a type the current user may see.
   */
  protected function visibleCount(string $type): int {
    $query = $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(TRUE)->condition('type', $type);
    EntityAccess::onlyVisibleNodes($query);
    return (int) $query->count()->execute();
  }

}
