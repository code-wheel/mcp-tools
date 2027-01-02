<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_search_api\Service;

use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Query\QueryInterface;
use Drupal\search_api\Utility\Utility;

/**
 * Service for Search API operations.
 */
class SearchApiService {

  /**
   * Up to how many results are checked one by one before they are counted.
   */
  private const CHECKED = 200;

  /**
   * Items one indexing call does at most.
   */
  public const INDEX_LIMIT = 200;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ?EntityFieldManagerInterface $entityFieldManager = NULL,
    protected ?EntityTypeBundleInfoInterface $bundleInfo = NULL,
  ) {}

  /**
   * List all search indexes with status.
   *
   * @return array
   *   List of indexes with their status.
   */
  public function listIndexes(): array {
    $storage = $this->entityTypeManager->getStorage('search_api_index');
    $indexes = $storage->loadMultiple();

    // Who may search needs the name of an index. How it is set up is for
    // "administer search_api", as its page.
    $manages = EntityAccess::permissionDenied('administer search_api', 'read how the indexes are set up') === NULL;
    $result = [];
    foreach ($indexes as $index) {
      /** @var \Drupal\search_api\IndexInterface $index */
      if (!$manages && !$index->status()) {
        continue;
      }
      $result[] = [
        'id' => $index->id(),
        'label' => $index->label(),
        'status' => $index->status() ? 'enabled' : 'disabled',
      ] + ($manages ? ['server' => $index->getServerId(), 'read_only' => $index->isReadOnly()] : []);
    }

    return [
      'success' => TRUE,
      'total' => count($result),
      'indexes' => $result,
    ];
  }

  /**
   * Get index details.
   *
   * @param string $id
   *   The index ID.
   *
   * @return array
   *   Index details including fields, datasources, and status.
   */
  public function getIndex(string $id): array {
    $index = $this->loadIndex($id);
    if (!$index) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' not found.",
        'code' => 'NOT_FOUND',
      ];
    }

    $fields = [];
    foreach ($index->getFields() as $field) {
      $fields[] = [
        'id' => $field->getFieldIdentifier(),
        'label' => $field->getLabel(),
        'type' => $field->getType(),
        'datasource' => $field->getDatasourceId(),
        'property_path' => $field->getPropertyPath(),
      ];
    }

    $datasources = [];
    foreach ($index->getDatasources() as $datasource) {
      $datasources[] = [
        'id' => $datasource->getPluginId(),
        'label' => $datasource->label(),
      ];
    }

    $tracker = $index->getTrackerInstance();
    $indexedCount = $tracker->getIndexedItemsCount();
    $totalCount = $tracker->getTotalItemsCount();

    return [
      'success' => TRUE,
      'index' => [
        'id' => $index->id(),
        'label' => $index->label(),
        'description' => $index->getDescription(),
        'status' => $index->status() ? 'enabled' : 'disabled',
        'server' => $index->getServerId(),
        'read_only' => $index->isReadOnly(),
        'datasources' => $datasources,
        'fields' => $fields,
        'field_count' => count($fields),
        'indexed' => $indexedCount,
        'total' => $totalCount,
        'remaining' => $totalCount - $indexedCount,
      ],
    ];
  }

  /**
   * Get indexing status for an index.
   *
   * @param string $id
   *   The index ID.
   *
   * @return array
   *   Indexing status with counts.
   */
  public function getIndexStatus(string $id): array {
    $index = $this->loadIndex($id);
    if (!$index) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' not found.",
        'code' => 'NOT_FOUND',
      ];
    }

    $tracker = $index->getTrackerInstance();
    $indexedCount = $tracker->getIndexedItemsCount();
    $totalCount = $tracker->getTotalItemsCount();
    $remaining = $totalCount - $indexedCount;
    $percentage = $totalCount > 0 ? round(($indexedCount / $totalCount) * 100, 2) : 100;

    return [
      'success' => TRUE,
      'index_id' => $id,
      'status' => [
        'total' => $totalCount,
        'indexed' => $indexedCount,
        'remaining' => $remaining,
        'percentage' => $percentage,
        'is_complete' => $remaining === 0,
      ],
    ];
  }

  /**
   * Mark all items for reindexing.
   *
   * @param string $id
   *   The index ID.
   *
   * @return array
   *   Result of the operation.
   */
  public function reindexIndex(string $id): array {
    $index = $this->loadIndex($id);
    if (!$index) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' not found.",
        'code' => 'NOT_FOUND',
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): the index's
    // own, "administer search_api".
    if (($denied = EntityAccess::denied($index, 'update')) !== NULL) {
      return $denied;
    }

    if (!$index->status()) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' is disabled.",
        'code' => 'INDEX_DISABLED',
      ];
    }

    if ($index->isReadOnly()) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' is read-only.",
        'code' => 'INDEX_READ_ONLY',
      ];
    }

    try {
      $index->reindex();
      $tracker = $index->getTrackerInstance();

      return [
        'success' => TRUE,
        'message' => "All items marked for reindexing on index '$id'.",
        'total_items' => $tracker->getTotalItemsCount(),
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to reindex: " . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Index a batch of items.
   *
   * @param string $id
   *   The index ID.
   * @param int $limit
   *   Maximum number of items to index.
   *
   * @return array
   *   Result of the operation.
   */
  public function indexItems(string $id, int $limit = 100): array {
    $index = $this->loadIndex($id);
    if (!$index) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' not found.",
        'code' => 'NOT_FOUND',
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): the index's
    // own, "administer search_api".
    if (($denied = EntityAccess::denied($index, 'update')) !== NULL) {
      return $denied;
    }

    if (!$index->status()) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' is disabled.",
        'code' => 'INDEX_DISABLED',
      ];
    }

    if ($index->isReadOnly()) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' is read-only.",
        'code' => 'INDEX_READ_ONLY',
      ];
    }

    // A call indexes a bounded part: a limit of 100000 ran the whole index
    // in one request.
    $limit = max(1, min($limit, self::INDEX_LIMIT));
    $server = $index->hasValidServer() ? $index->getServerInstance() : NULL;
    if ($server === NULL || !$server->isAvailable()) {
      return [
        'success' => FALSE,
        'error' => "The search server of index '$id' is not available. Nothing was indexed.",
        'code' => 'SERVER_UNAVAILABLE',
      ];
    }

    try {
      $indexed = $index->indexItems($limit);
      $tracker = $index->getTrackerInstance();
      $remaining = $tracker->getTotalItemsCount() - $tracker->getIndexedItemsCount();
      // Search API answers 0 when another run holds the index or the
      // backend failed, and only logs why.
      if ($indexed === 0 && $remaining > 0) {
        return [
          'success' => FALSE,
          'error' => "Nothing was indexed on index '$id', and $remaining items are waiting. Another indexing run may hold it, or the backend failed: see the site log (mcp_tools_analyze_watchdog), then call again.",
          'code' => 'NOTHING_INDEXED',
          'remaining' => $remaining,
        ];
      }

      return [
        'success' => TRUE,
        'message' => "Indexed $indexed items on index '$id'." . ($remaining > 0 ? " $remaining are left: call again." : ' The index is complete.'),
        'items_indexed' => $indexed,
        'remaining' => $remaining,
        'is_complete' => $remaining === 0,
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to index items: " . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Clear all indexed data from an index.
   *
   * @param string $id
   *   The index ID.
   *
   * @return array
   *   Result of the operation.
   */
  public function clearIndex(string $id): array {
    $index = $this->loadIndex($id);
    if (!$index) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' not found.",
        'code' => 'NOT_FOUND',
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): the index's
    // own, "administer search_api".
    if (($denied = EntityAccess::denied($index, 'update')) !== NULL) {
      return $denied;
    }

    if (!$index->status()) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' is disabled.",
        'code' => 'INDEX_DISABLED',
      ];
    }

    if ($index->isReadOnly()) {
      return [
        'success' => FALSE,
        'error' => "Index '$id' is read-only.",
        'code' => 'INDEX_READ_ONLY',
      ];
    }

    try {
      $index->clear();
      $tracker = $index->getTrackerInstance();

      return [
        'success' => TRUE,
        'message' => "Index '$id' has been cleared.",
        'items_to_reindex' => $tracker->getTotalItemsCount(),
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to clear index: " . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * List all search servers.
   *
   * @return array
   *   List of servers.
   */
  public function listServers(): array {
    $storage = $this->entityTypeManager->getStorage('search_api_server');
    $servers = $storage->loadMultiple();

    $result = [];
    foreach ($servers as $server) {
      /** @var \Drupal\search_api\ServerInterface $server */
      $result[] = [
        'id' => $server->id(),
        'label' => $server->label(),
        'status' => $server->status() ? 'enabled' : 'disabled',
        'backend' => $server->getBackendId(),
      ];
    }

    return [
      'success' => TRUE,
      'total' => count($result),
      'servers' => $result,
    ];
  }

  /**
   * Get server details.
   *
   * @param string $id
   *   The server ID.
   *
   * @return array
   *   Server details.
   */
  public function getServer(string $id): array {
    $storage = $this->entityTypeManager->getStorage('search_api_server');
    $server = $storage->load($id);

    if (!$server) {
      return [
        'success' => FALSE,
        'error' => "Server '$id' not found.",
        'code' => 'NOT_FOUND',
      ];
    }

    /** @var \Drupal\search_api\ServerInterface $server */
    $backend = $server->getBackend();

    // Get indexes using this server.
    $indexStorage = $this->entityTypeManager->getStorage('search_api_index');
    $indexes = $indexStorage->loadByProperties(['server' => $id]);
    $indexList = [];
    foreach ($indexes as $index) {
      /** @var \Drupal\search_api\IndexInterface $index */
      $indexList[] = [
        'id' => $index->id(),
        'label' => $index->label(),
        'status' => $index->status() ? 'enabled' : 'disabled',
      ];
    }

    // Check if server is available.
    $available = FALSE;
    try {
      $available = $server->isAvailable();
    }
    catch (\Exception $e) {
      // Server not available.
    }

    return [
      'success' => TRUE,
      'server' => [
        'id' => $server->id(),
        'label' => $server->label(),
        'description' => $server->getDescription(),
        'status' => $server->status() ? 'enabled' : 'disabled',
        'backend' => $server->getBackendId(),
        'backend_label' => $backend->label(),
        'available' => $available,
        'indexes' => $indexList,
        'index_count' => count($indexList),
      ],
    ];
  }

  /**
   * Search content using a Search API index.
   *
   * @param string $indexId
   *   The index ID to search.
   * @param string $keywords
   *   Search keywords.
   * @param array $filters
   *   Optional filters (field => value pairs).
   * @param int $limit
   *   Maximum results to return.
   * @param int $offset
   *   Pagination offset.
   *
   * @return array
   *   Search results with items and metadata.
   */
  public function search(string $indexId, string $keywords, array $filters = [], int $limit = 25, int $offset = 0): array {
    $index = $this->loadIndex($indexId);
    if (!$index) {
      return [
        'success' => FALSE,
        'error' => "Index '$indexId' not found.",
        'code' => 'NOT_FOUND',
      ];
    }

    if (!$index->status()) {
      return [
        'success' => FALSE,
        'error' => "Index '$indexId' is disabled.",
        'code' => 'INDEX_DISABLED',
      ];
    }

    try {
      $query = $index->query();

      // A match, a filter or an excerpt on a field the user may not view
      // tells its value.
      $hidden = $this->hiddenFields($index);
      $hiddenText = $hidden === [] ? [] : array_intersect($index->getFulltextFields(), $hidden);

      // Set search keywords.
      $searched = [];
      $leavesOut = FALSE;
      if (!empty($keywords)) {
        // The backend finds every item by a word it drops as too short, and
        // stops with an error at a longer one.
        if ($index->getFulltextFields() === []) {
          return [
            'success' => FALSE,
            'error' => "Index '$indexId' has no text field to search for words. Search without keywords, or use another index.",
          ];
        }
        $searched = array_values(array_diff((array) $index->getFulltextFields(), $hidden));
        if ($hiddenText !== []) {
          if ($searched === []) {
            return [
              'success' => FALSE,
              'error' => "This user may view none of the fields that index '$indexId' searches. Search without keywords, or use another index.",
              'code' => 'ACCESS_DENIED',
            ];
          }
          $query->setFulltextFields($searched);
        }
        $query->keys($keywords);
        // A word to leave out ("-word") would leave an item out for a field
        // that is hidden on it, and its absence told. So it is found
        // without those words, and they are applied below, to what the user
        // may view of each item.
        $keys = $query->getKeys();
        $wanted = self::withoutExclusions($keys);
        $leavesOut = $wanted !== $keys;
        if ($leavesOut) {
          $query->keys($wanted);
        }
      }

      // Apply filters. One the index cannot use is refused: it was dropped,
      // and the results looked filtered.
      foreach ($filters as $field => $value) {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/i', (string) $field) || !$index->getField($field)) {
          return [
            'success' => FALSE,
            'error' => "Index '$indexId' has no field '$field' to filter on. mcp_search_api_get_index lists its fields.",
          ];
        }
        if (in_array($field, $hidden, TRUE)) {
          return [
            'success' => FALSE,
            'error' => "This user may not view the field '$field' of index '$indexId', so they may not filter on it. Leave that filter out.",
            'code' => 'ACCESS_DENIED',
          ];
        }
        $query->addCondition($field, $value);
      }

      // Set pagination.
      $offset = max(0, $offset);
      $length = max(0, min($limit, 100));
      $query->range($offset, $length);
      // Best match first, and a fixed order among equal ones: without it a
      // database may order each page its own way, and then one page repeats
      // the items of another and some are on none.
      $query->sort('search_api_relevance', QueryInterface::SORT_DESC);
      $query->sort('search_api_id');

      // Execute search.
      $results = $query->execute();
      // The database backend counts as a string.
      $total = (int) $results->getResultCount();
      $found = $results->getResultItems();

      // The backend's count answers questions about what the user may not
      // see: a word of a title and a guess at a hidden value, or at the text
      // of a draft, gave 1 or 0, also for a page after the last. So a small
      // result is checked item by item, and counted then. A large one has
      // the backend's count, which tells of one item only to who can make
      // the rest of it just that large; and it counts what the pages leave
      // out: what the user may not view, and items with a word to leave out.
      $checked = $offset === 0 && $total <= count($found);
      // Words come with the fields they were searched in: an index that has
      // none for them refused them above.
      $asked = $searched !== [] || $filters !== [] || empty($keywords);
      if (!$checked && $asked && $total > 0 && $total <= self::CHECKED) {
        $whole = $query->getOriginalQuery();
        $whole->range(0, self::CHECKED);
        $found = $whole->execute()->getResultItems();
        $checked = TRUE;
      }
      $rows = $this->mayBeTold($index, $found, $keywords, $searched, array_keys($filters), $leavesOut);
      $notShown = 0;
      if ($checked) {
        $total = count($rows);
        $rows = array_slice($rows, $offset, $length, TRUE);
      }
      else {
        // Said, so that a short page is not taken for the last one.
        $notShown = count($found) - count($rows);
      }

      $items = [];
      foreach ($rows as ['item' => $resultItem, 'entity' => $original, 'score' => $score]) {
        $item = [
          'id' => $resultItem->getId(),
          'score' => $score,
        ];

        // Try to get the original entity.
        try {
          $entity = $resultItem->getOriginalObject()->getValue();
          if ($entity) {
            $item['entity_type'] = $entity->getEntityTypeId();
            $item['bundle'] = $entity->bundle();
            $item['entity_id'] = $entity->id();
            $item['label'] = $entity->label();
            $item['uuid'] = $entity->uuid();

            // Add URL if available.
            if ($entity->hasLinkTemplate('canonical')) {
              try {
                $item['url'] = $entity->toUrl('canonical')->toString();
              }
              catch (\Exception $e) {
                // URL generation failed, skip.
              }
            }
          }
        }
        catch (\Exception $e) {
          // Could not load entity, include basic info only.
        }

        // Include excerpt if available.
        $excerpt = $resultItem->getExcerpt();
        // The backend's excerpt is of any text field: none where one of
        // them is not for this user.
        if ($excerpt && $hiddenText === [] && $this->showsAll($original, $index, (array) $index->getFulltextFields())) {
          $item['excerpt'] = strip_tags($excerpt);
        }

        $items[] = $item;
      }

      return [
        'success' => TRUE,
        'data' => [
          'items' => $items,
          'total' => $total,
          'not_shown' => $notShown,
          'limit' => $limit,
          'offset' => $offset,
          // Counted on what the backend gave, not on what is shown: with a
          // result the user may not see, it said there was more after the
          // last page.
          'has_more' => $offset + ($checked ? $length : count($found)) < $total,
          'index' => $indexId,
          'keywords' => $keywords,
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Search failed: ' . $e->getMessage(),
        'code' => 'SEARCH_ERROR',
      ];
    }
  }

  /**
   * The fields of an index the current user may not view.
   *
   * @return string[]
   *   Their IDs in the index.
   */
  protected function hiddenFields(IndexInterface $index): array {
    if (!EntityAccess::applies()) {
      return [];
    }
    $hidden = [];
    foreach ($index->getFields() as $id => $field) {
      foreach ($this->sources($field) as [$datasourceId, $path]) {
        if ($this->pathHidden($index, $datasourceId, $path)) {
          $hidden[] = (string) $id;
          break;
        }
      }
    }
    return $hidden;
  }

  /**
   * Where an indexed field takes its value from.
   *
   * @return array<int, array{0: string|null, 1: string}>
   *   Datasource ID and property path of each source: an aggregated field
   *   has several.
   */
  private function sources(object $field): array {
    $combined = $field->getConfiguration()['fields'] ?? [];
    if ($field->getDatasourceId() !== NULL || !is_array($combined) || $combined === []) {
      return [[$field->getDatasourceId(), $field->getPropertyPath()]];
    }
    return array_map(static fn($id): array => Utility::splitCombinedId((string) $id), array_values($combined));
  }

  /**
   * Whether a field on the way of a property path is not for this user.
   */
  private function pathHidden(IndexInterface $index, ?string $datasourceId, string $path): bool {
    $datasource = $datasourceId === NULL ? NULL : $index->getDatasource($datasourceId);
    $type = $datasource?->getEntityTypeId();
    if ($type === NULL) {
      return FALSE;
    }
    $bundles = array_keys($datasource->getBundles());
    $segments = explode(':', $path);
    while ($segments !== []) {
      $name = array_shift($segments);
      $next = NULL;
      foreach ($bundles as $bundle) {
        $definition = $this->entityFieldManager?->getFieldDefinitions($type, (string) $bundle)[$name] ?? NULL;
        if ($definition === NULL) {
          continue;
        }
        if (!$this->entityTypeManager->getAccessControlHandler($type)->fieldAccess('view', $definition)) {
          return TRUE;
        }
        $next = $definition->getSetting('target_type');
      }
      // On to the referenced entity's fields: "uid:entity:mail".
      if ($next === NULL || array_shift($segments) !== 'entity') {
        break;
      }
      $type = $next;
      $bundles = array_keys($this->bundleInfo?->getBundleInfo($type) ?? []);
    }
    return FALSE;
  }

  /**
   * What the user may be told of these results, in order, by item ID.
   *
   * Only what the user may view is shown: label, URL and excerpt went out
   * for every result, unpublished ones too, on an index without the
   * content_access processor. An item they may not view, or that cannot be
   * loaded, is not told of at all: counted, it told that it has the words.
   * Nor is an item that was found by a field hidden on it: a field can be
   * hidden on one item and not on another.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\search_api\Item\ItemInterface[] $found
   *   The results.
   * @param string $keywords
   *   What was searched for.
   * @param string[] $searched
   *   The fields that were searched.
   * @param string[] $filtered
   *   The fields that were filtered on.
   * @param bool $leavesOut
   *   Whether the keywords have words to leave out, which the results were
   *   found without: each is then searched again.
   *
   * @return array<string, array{item: object, entity: \Drupal\Core\Entity\EntityInterface, score: mixed}>
   *   The results, by item ID. Without those the user may not view: also to
   *   count one would tell that it has the words.
   */
  private function mayBeTold(IndexInterface $index, array $found, string $keywords, array $searched, array $filtered, bool $leavesOut): array {
    $rows = [];
    $narrower = [];
    foreach ($found as $item) {
      $id = (string) $item->getId();
      try {
        $entity = $item->getOriginalObject()?->getValue();
      }
      catch (\Exception) {
        $entity = NULL;
      }
      if (!$entity instanceof EntityInterface || !$entity->access('view') || !$this->showsAll($entity, $index, $filtered)) {
        continue;
      }
      $rows[$id] = ['item' => $item, 'entity' => $entity, 'score' => $item->getScore()];
      $shown = array_values(array_filter($searched, fn(string $field): bool => $this->showsAll($entity, $index, [$field])));
      if ($leavesOut || count($shown) < count($searched)) {
        $narrower[implode(' ', $shown)][] = $id;
      }
    }
    // Searched again by the fields each of them shows: one query for all
    // that show the same.
    foreach ($narrower as $fields => $ids) {
      $scores = $this->scoresBy($index, $keywords, array_filter(explode(' ', (string) $fields)), $ids);
      foreach ($ids as $id) {
        if (isset($scores[$id])) {
          $rows[$id]['score'] = $scores[$id];
        }
        else {
          unset($rows[$id]);
        }
      }
    }
    // The order came from the hidden fields too.
    if ($narrower !== []) {
      uasort($rows, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    }
    return $rows;
  }

  /**
   * Search keys without the words to leave out, or NULL when none is left.
   */
  private static function withoutExclusions(mixed $keys): mixed {
    if (!is_array($keys)) {
      return $keys;
    }
    if (!empty($keys['#negation'])) {
      return NULL;
    }
    $wanted = [];
    $words = 0;
    foreach ($keys as $name => $key) {
      if (is_int($name)) {
        $key = self::withoutExclusions($key);
        if ($key === NULL) {
          continue;
        }
        $words++;
      }
      $wanted[$name] = $key;
    }
    return $words === 0 ? NULL : $wanted;
  }

  /**
   * The scores of these items when only these fields are searched.
   *
   * @return array<string, float>
   *   By item ID. Without those that are not found so, and empty when the
   *   backend cannot say: they are then not shown.
   */
  private function scoresBy(IndexInterface $index, string $keywords, array $fields, array $itemIds): array {
    if ($fields === []) {
      return [];
    }
    try {
      $query = $index->query();
      $query->setFulltextFields(array_values($fields));
      $query->keys($keywords);
      $query->addCondition('search_api_id', $itemIds, 'IN');
      $query->range(0, count($itemIds));
      return array_map(static fn(object $item): float => (float) $item->getScore(), $query->execute()->getResultItems());
    }
    catch (\Exception) {
      return [];
    }
  }

  /**
   * Whether this item shows the user every one of these indexed fields.
   */
  private function showsAll(EntityInterface $entity, IndexInterface $index, array $fieldIds): bool {
    foreach ($fieldIds as $id) {
      $field = $index->getField((string) $id);
      foreach ($field === NULL ? [] : $this->sources($field) as [$datasourceId, $path]) {
        if ($datasourceId === 'entity:' . $entity->getEntityTypeId() && !EntityAccess::showsField($entity, explode(':', $path)[0])) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Load an index by ID.
   *
   * @param string $id
   *   The index ID.
   *
   * @return \Drupal\search_api\IndexInterface|null
   *   The index or null if not found.
   */
  protected function loadIndex(string $id): ?IndexInterface {
    $storage = $this->entityTypeManager->getStorage('search_api_index');
    $index = $storage->load($id);
    return $index instanceof IndexInterface ? $index : NULL;
  }

}
