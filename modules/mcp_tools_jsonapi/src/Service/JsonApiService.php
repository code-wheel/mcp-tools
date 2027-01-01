<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_jsonapi\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Entity\RevisionableEntityBundleInterface;
use Drupal\mcp_tools\Service\ActiveWorkspace;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\mcp_tools\Service\EntityValidation;
use Drupal\mcp_tools\Service\TextLoss;

/**
 * Service for JSON:API entity operations via MCP.
 */
class JsonApiService {

  /**
   * Entity types that are always blocked (security-critical).
   */
  protected const ALWAYS_BLOCKED = [
    'user',
    'shortcut',
    'shortcut_set',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ResourceTypeRepositoryInterface $resourceTypeRepository,
    protected EntityRepositoryInterface $entityRepository,
    protected ConfigFactoryInterface $configFactory,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected AccountProxyInterface $currentUser,
    protected ?TimeInterface $time = NULL,
    protected ?WhereUsed $whereUsed = NULL,
    protected ?EntityFieldManagerInterface $entityFieldManager = NULL,
  ) {}

  /**
   * Discover available entity types exposed via JSON:API.
   *
   * @return array
   *   List of available entity types with metadata.
   */
  public function discoverTypes(): array {
    $resourceTypes = $this->resourceTypeRepository->all();
    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    $allowedTypes = $config->get('allowed_entity_types') ?? [];

    $types = [];
    foreach ($resourceTypes as $resourceType) {
      $entityTypeId = $resourceType->getEntityTypeId();
      $bundle = $resourceType->getBundle();

      // Skip if blocked.
      if ($this->isEntityTypeBlocked($entityTypeId)) {
        continue;
      }

      // Skip if not in allowlist (when allowlist is not empty).
      if (!empty($allowedTypes) && !in_array($entityTypeId, $allowedTypes, TRUE)) {
        continue;
      }

      // Skip internal resource types.
      if ($resourceType->isInternal()) {
        continue;
      }

      $entityType = $this->entityTypeManager->getDefinition($entityTypeId);

      // What a type has, and nothing it has not: most have no bundle of
      // their own and support neither revisions nor translations.
      $type = [
        'entity_type' => $entityTypeId,
        'bundle' => $bundle,
        'resource_type' => $resourceType->getTypeName(),
        'label' => (string) $entityType->getLabel(),
      ];
      $bundleLabel = $bundle !== $entityTypeId ? $this->getBundleLabel($entityTypeId, $bundle) : NULL;
      if ($bundleLabel !== NULL) {
        $type['bundle_label'] = $bundleLabel;
      }
      if ($entityType->isRevisionable()) {
        $type['supports_revisions'] = TRUE;
      }
      if ($entityType->isTranslatable()) {
        $type['supports_translations'] = TRUE;
      }
      $types[] = $type;
    }

    // Sort by entity type and bundle.
    usort($types, fn($a, $b) =>
      strcmp($a['entity_type'], $b['entity_type']) ?: strcmp($a['bundle'], $b['bundle'])
    );

    return [
      'success' => TRUE,
      'data' => [
        'types' => $types,
        'total' => count($types),
      ],
    ];
  }

  /**
   * Get a single entity by type and UUID.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $uuid
   *   Entity UUID.
   * @param string|null $bundle
   *   Optional bundle filter.
   *
   * @return array
   *   Entity data or error.
   */
  public function getEntity(string $entityType, string $uuid, ?string $bundle = NULL): array {
    if ($this->isEntityTypeBlocked($entityType)) {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not accessible via JSON:API tools.",
      ];
    }

    try {
      $entity = $this->entityRepository->loadEntityByUuid($entityType, $uuid);

      if (!$entity) {
        return [
          'success' => FALSE,
          'error' => "Entity not found: $entityType with UUID $uuid",
        ];
      }

      if ($bundle && $entity->bundle() !== $bundle) {
        return [
          'success' => FALSE,
          'error' => "Entity exists but is not of bundle '$bundle'.",
        ];
      }

      // Check access.
      if (!$entity->access('view', $this->currentUser)) {
        return [
          'success' => FALSE,
          'error' => 'Access denied to view this entity.',
        ];
      }

      return [
        'success' => TRUE,
        'data' => $this->serializeEntity($entity),
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to load entity: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * List entities with optional filters.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string|null $bundle
   *   Optional bundle filter.
   * @param array $filters
   *   Optional field filters.
   * @param int $limit
   *   Maximum items to return.
   * @param int $offset
   *   Pagination offset.
   *
   * @return array
   *   List of entities or error.
   */
  public function listEntities(string $entityType, ?string $bundle = NULL, array $filters = [], int $limit = 25, int $offset = 0): array {
    if ($this->isEntityTypeBlocked($entityType)) {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not accessible via JSON:API tools.",
      ];
    }

    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    $maxItems = $config->get('max_items_per_page') ?? 50;
    $limit = min($limit, $maxItems);

    try {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $entityTypeDef = $this->entityTypeManager->getDefinition($entityType);

      $query = $storage->getQuery()
        ->accessCheck(TRUE)
        ->range($offset, $limit);

      // Filter by bundle if specified.
      if ($bundle && $bundleKey = $entityTypeDef->getKey('bundle')) {
        $query->condition($bundleKey, $bundle);
      }

      // Apply field filters. A filter that cannot be used is refused: it was
      // dropped, and the answer looked filtered.
      foreach ($filters as $field => $value) {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/i', (string) $field)) {
          return [
            'success' => FALSE,
            'error' => "Filter '$field' is not a field name. Give a field of $entityType, like {\"status\": 1}.",
          ];
        }
        if ($this->isHiddenField($entityType, $bundle, (string) $field)) {
          return [
            'success' => FALSE,
            'error' => "This user may not view $field of $entityType, so the list cannot be filtered by it.",
          ];
        }
        $query->condition($field, $value);
      }

      $this->onlyVisible($query, $entityType, $filters);

      // Sort by ID descending (newest first).
      if ($idKey = $entityTypeDef->getKey('id')) {
        $query->sort($idKey, 'DESC');
      }

      $ids = $query->execute();
      $entities = $storage->loadMultiple($ids);

      $items = [];
      $notShown = 0;
      foreach ($entities as $entity) {
        if (!$entity instanceof ContentEntityInterface) {
          continue;
        }
        // What the user may see, as core's JSON:API asks of each item, and
        // as the get of one item here asks it, whatever access.entity_access
        // says: the query's access check leaves drafts in on a site without
        // node grants, and their whole text went out.
        if (!$entity->access('view', $this->currentUser)) {
          $notShown++;
          continue;
        }
        $items[] = $this->serializeEntity($entity);
      }

      // Get total count.
      $countQuery = $storage->getQuery()->accessCheck(TRUE);
      if ($bundle && $bundleKey = $entityTypeDef->getKey('bundle')) {
        $countQuery->condition($bundleKey, $bundle);
      }
      foreach ($filters as $field => $value) {
        if (preg_match('/^[a-z_][a-z0-9_]*$/i', $field)) {
          $countQuery->condition($field, $value);
        }
      }
      $this->onlyVisible($countQuery, $entityType, $filters);
      $total = $countQuery->count()->execute();

      return [
        'success' => TRUE,
        'data' => [
          'items' => $items,
          'total' => (int) $total,
          // Items on this page the user may not see: counted, not shown.
          'not_shown' => $notShown,
          'limit' => $limit,
          'offset' => $offset,
          'has_more' => ($offset + $limit) < $total,
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to list entities: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Keeps a filtered list to what the user may see, the counts with it.
   *
   * A plain list counts the drafts it does not show. With a filter that
   * count answered questions about them: is there one with this title?
   */
  private function onlyVisible(QueryInterface $query, string $entityType, array $filters): void {
    if ($filters === []) {
      return;
    }
    match ($entityType) {
      'node' => EntityAccess::onlyVisibleNodes($query),
      'taxonomy_term' => EntityAccess::onlyVisibleTerms($query),
      default => NULL,
    };
  }

  /**
   * Whether the user may not view a field, on the bundle or on any with it.
   *
   * A list filtered by a field that is not shown tells which items hold the
   * value. Core's JSON:API refuses such a filter too.
   */
  private function isHiddenField(string $entityType, ?string $bundle, string $field): bool {
    $handler = $this->entityTypeManager->getAccessControlHandler($entityType);
    $bundles = $this->entityFieldManager?->getFieldMap()[$entityType][$field]['bundles'] ?? [];
    foreach ($bundle !== NULL && isset($bundles[$bundle]) ? [$bundle] : $bundles as $name) {
      $definition = $this->entityFieldManager->getFieldDefinitions($entityType, $name)[$field] ?? NULL;
      if ($definition !== NULL && !$handler->fieldAccess('view', $definition, $this->currentUser)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Create a new entity.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $bundle
   *   Bundle/type.
   * @param array $fields
   *   Field values.
   *
   * @return array
   *   Created entity data or error.
   */
  public function createEntity(string $entityType, string $bundle, array $fields): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    if (!$config->get('allow_write_operations')) {
      return [
        'success' => FALSE,
        'error' => 'Write operations are disabled for JSON:API tools.',
      ];
    }

    if ($this->isEntityTypeBlocked($entityType)) {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not accessible via JSON:API tools.",
      ];
    }

    try {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $entityTypeDef = $this->entityTypeManager->getDefinition($entityType);

      // Build entity values with bundle.
      $values = $fields;
      if ($bundleKey = $entityTypeDef->getKey('bundle')) {
        $values[$bundleKey] = $bundle;
      }

      $entity = $storage->create($values);
      $unknown = array_values(array_filter(array_keys($fields), fn($name) => !$entity->hasField((string) $name)));
      if ($unknown !== []) {
        return [
          'success' => FALSE,
          'error' => "$entityType:$bundle has no field " . implode(', ', $unknown) . '. Nothing was saved.',
        ];
      }

      // Check create access.
      if (!$entity->access('create', $this->currentUser)) {
        return [
          'success' => FALSE,
          'error' => 'Access denied to create this entity type.',
        ];
      }
      // Field access and Drupal's validation, as JSON:API runs them.
      if (($stamped = self::stampedFields($entity, $fields)) !== NULL) {
        return $stamped;
      }
      $denied = EntityValidation::notEditable($entity, array_keys($fields), $this->currentUser);
      if ($denied !== []) {
        return [
          'success' => FALSE,
          'error' => 'This user may not set ' . implode(', ', $denied) . '. Nothing was saved.',
        ];
      }
      if (($problem = EntityValidation::problem($entity)) !== NULL) {
        return ['success' => FALSE, 'error' => $problem];
      }

      $entity->save();

      $this->auditLogger->logSuccess('jsonapi_create', $entityType, $entity->uuid(), [
        'bundle' => $bundle,
        'id' => $entity->id(),
      ]);

      return [
        'success' => TRUE,
        'data' => $this->serializeEntity($entity),
        'message' => "Created $entityType entity with ID " . $entity->id() . self::textNotice($entity, $fields),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('jsonapi_create', $entityType, 'new', [
        'error' => $e->getMessage(),
      ]);
      return [
        'success' => FALSE,
        'error' => 'Failed to create entity: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Update an existing entity.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $uuid
   *   Entity UUID.
   * @param array $fields
   *   Field values to update.
   *
   * @return array
   *   Updated entity data or error.
   */
  public function updateEntity(string $entityType, string $uuid, array $fields): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    if (!$config->get('allow_write_operations')) {
      return [
        'success' => FALSE,
        'error' => 'Write operations are disabled for JSON:API tools.',
      ];
    }

    if ($this->isEntityTypeBlocked($entityType)) {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not accessible via JSON:API tools.",
      ];
    }

    try {
      $entity = $this->entityRepository->loadEntityByUuid($entityType, $uuid);

      if (!$entity) {
        return [
          'success' => FALSE,
          'error' => "Entity not found: $entityType with UUID $uuid",
        ];
      }
      // A paragraph's revisions belong to the page that holds it. With a
      // draft of the page waiting, a paragraph revision made here is one no
      // revision of the page points to, and the change was lost (found
      // 2026-11-28).
      if ($entity->getEntityType()->get('entity_revision_parent_type_field') && $this->waits($entity)) {
        return [
          'success' => FALSE,
          'error' => "This $entityType belongs to content that has a draft waiting, and a change made here would reach neither the draft nor what is live. Publish the draft or take it back first (mcp_moderation_set_state). Nothing was saved.",
        ];
      }
      $entity = $this->versionToEdit($entity);

      // Check update access.
      if (!$entity->access('update', $this->currentUser)) {
        return [
          'success' => FALSE,
          'error' => 'Access denied to update this entity.',
        ];
      }

      // A field the entity does not have was skipped, and the answer said
      // updated.
      $unknown = array_values(array_filter(array_keys($fields), fn($name) => !$entity->hasField((string) $name)));
      if ($unknown !== []) {
        return [
          'success' => FALSE,
          'error' => "This $entityType has no field " . implode(', ', $unknown) . '. Nothing was saved.',
        ];
      }
      if (($stamped = self::stampedFields($entity, $fields)) !== NULL) {
        return $stamped;
      }
      $denied = EntityValidation::notEditable($entity, array_keys($fields), $this->currentUser);
      if ($denied !== []) {
        return [
          'success' => FALSE,
          'error' => 'This user may not set ' . implode(', ', $denied) . '. Nothing was saved.',
        ];
      }

      // Update fields.
      foreach ($fields as $fieldName => $value) {
        $entity->set($fieldName, $value);
      }
      if (($problem = EntityValidation::problem($entity, array_keys($fields))) !== NULL) {
        return ['success' => FALSE, 'error' => $problem];
      }

      $entity->save();

      $this->auditLogger->logSuccess('jsonapi_update', $entityType, $uuid, [
        'fields_updated' => array_keys($fields),
      ]);

      // A revision that is not the live one waits (moderation): say so,
      // as the content tools do. In a workspace the tool base says where
      // the change went.
      $waits = $entity instanceof RevisionableInterface && $entity->getEntityType()->isRevisionable()
        && !$entity->isDefaultRevision() && ActiveWorkspace::get() === NULL;
      return [
        'success' => TRUE,
        'data' => $this->serializeEntity($entity),
        'message' => "Updated $entityType entity." . self::textNotice($entity, $fields)
          . ($waits ? ' The change went to the draft that waits, not to what is live: publish it with mcp_moderation_set_state.' : ''),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('jsonapi_update', $entityType, $uuid, [
        'error' => $e->getMessage(),
      ]);
      return [
        'success' => FALSE,
        'error' => 'Failed to update entity: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Whether a newer revision than the live one waits.
   */
  private function waits(EntityInterface $entity): bool {
    $storage = $this->entityTypeManager->getStorage($entity->getEntityTypeId());
    return $entity instanceof RevisionableInterface && $entity->getEntityType()->isRevisionable()
      && $storage instanceof RevisionableStorageInterface
      && (int) $storage->getLatestRevisionId($entity->id()) !== (int) $entity->getRevisionId();
  }

  /**
   * The refusal when the fields name who made a revision, or when.
   *
   * That is the site's to say: the tool stamps the user and the time of the
   * call. Given as fields they came after the stamp, so a caller credited a
   * revision to another user and dated it back (found 2026-11-28). A node
   * keeps them from everyone by field access; a term, a media item or a
   * block does not.
   */
  private static function stampedFields(EntityInterface $entity, array $fields): ?array {
    $type = $entity->getEntityType();
    $stamped = array_values(array_intersect(array_map('strval', array_keys($fields)), array_filter([
      $type->getRevisionMetadataKey('revision_user'),
      $type->getRevisionMetadataKey('revision_created'),
    ])));
    if ($stamped === []) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => implode(' and ', $stamped) . ' are set by the site: the user and the time of the call. Leave them out. Nothing was saved.',
    ];
  }

  /**
   * The version an update is made on: revisions as Drupal itself keeps them.
   *
   * The tool saved into what is live with no new revision. Drupal's own
   * JSON:API makes one where the bundle asks for it. On moderated content
   * with a draft that waits, the change was public at once and the draft
   * left behind: the newest version is edited, as the content tools do.
   * An entity whose revisions belong to its host (a paragraph) is saved in
   * place, as before.
   */
  private function versionToEdit(EntityInterface $entity): EntityInterface {
    if (!$entity instanceof RevisionableInterface || !$entity->getEntityType()->isRevisionable()) {
      return $entity;
    }
    $waits = $this->waits($entity);
    $bundleType = $entity->getEntityType()->getBundleEntityType();
    $bundle = $bundleType ? $this->entityTypeManager->getStorage($bundleType)->load($entity->bundle()) : NULL;
    if (!$waits && !($bundle instanceof RevisionableEntityBundleInterface && $bundle->shouldCreateNewRevision())) {
      return $entity;
    }
    $edit = LatestRevision::forEdit($this->entityTypeManager, $entity->getEntityTypeId(), $entity->id());
    if (!$edit instanceof EntityInterface) {
      return $entity;
    }
    if ($edit instanceof RevisionLogInterface) {
      $edit->setRevisionUserId((int) $this->currentUser->id());
      // The clock, not the request time: a long STDIO session keeps the
      // request time it started with.
      $edit->setRevisionCreationTime($this->time?->getCurrentTime() ?? time());
      $edit->setRevisionLogMessage('Updated via MCP Tools (JSON:API)');
    }
    return $edit;
  }

  /**
   * What the text formats do not let through, as a sentence to append.
   */
  private static function textNotice(object $entity, array $fields): string {
    $notice = $entity instanceof FieldableEntityInterface ? TextLoss::notice($entity, $fields) : '';
    return $notice === '' ? '' : ' ' . $notice;
  }

  /**
   * The content a delete would reach, or NULL where it would be refused.
   *
   * The rules of deleteEntity() that need no count: writing is on for the
   * JSON:API tools, the type is one they take, the entity is there and
   * this user may delete it. For the question before the delete, which is
   * asked before the delete itself: it must name nothing of what the
   * delete then refuses.
   */
  public function deletable(string $entityType, string $uuid): ?ContentEntityInterface {
    if (!$this->configFactory->get('mcp_tools_jsonapi.settings')->get('allow_write_operations') || $this->isEntityTypeBlocked($entityType)) {
      return NULL;
    }
    try {
      $entity = $this->entityRepository->loadEntityByUuid($entityType, $uuid);
    }
    catch (\Throwable) {
      return NULL;
    }
    return $entity instanceof ContentEntityInterface && $entity->access('delete', $this->currentUser) ? $entity : NULL;
  }

  /**
   * Deletes an entity.
   *
   * @param string $entityType
   *   The entity type.
   * @param string $uuid
   *   The UUID of the entity.
   *
   * @return array<string, mixed>
   *   The result.
   */
  public function deleteEntity(string $entityType, string $uuid): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    if (!$config->get('allow_write_operations')) {
      return [
        'success' => FALSE,
        'error' => 'Write operations are disabled for JSON:API tools.',
      ];
    }

    if ($this->isEntityTypeBlocked($entityType)) {
      return [
        'success' => FALSE,
        'error' => "Entity type '$entityType' is not accessible via JSON:API tools.",
      ];
    }

    try {
      $entity = $this->entityRepository->loadEntityByUuid($entityType, $uuid);

      if (!$entity) {
        return [
          'success' => FALSE,
          'error' => "Entity not found: $entityType with UUID $uuid",
        ];
      }

      // Check delete access.
      if (!$entity->access('delete', $this->currentUser)) {
        return [
          'success' => FALSE,
          'error' => 'Access denied to delete this entity.',
        ];
      }

      $id = $entity->id();
      $label = $entity->label();
      // Asked before the delete: what uses it, and what Drupal deletes
      // with it. Drupal says neither.
      $left = $entity instanceof ContentEntityInterface && $this->whereUsed !== NULL
        ? $this->whereUsed->left($entity)
        : WhereUsed::NOTHING;
      $entity->delete();

      $this->auditLogger->logSuccess('jsonapi_delete', $entityType, $uuid, [
        'id' => $id,
        'label' => $label,
        'used_by_count' => $left['used_by_count'],
        'goes_with_it' => $left['goes_with_it'],
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'deleted' => TRUE,
          'entity_type' => $entityType,
          'uuid' => $uuid,
          'id' => $id,
          'label' => $label,
          'used_by' => $left['used_by'],
          'used_by_count' => $left['used_by_count'],
          'goes_with_it' => $left['goes_with_it'],
        ],
        'message' => "Deleted $entityType entity: $label." . ($left['sentence'] !== '' ? ' ' . $left['sentence'] : ''),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('jsonapi_delete', $entityType, $uuid, [
        'error' => $e->getMessage(),
      ]);
      return [
        'success' => FALSE,
        'error' => 'Failed to delete entity: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Check if an entity type is blocked.
   *
   * @param string $entityType
   *   Entity type ID.
   *
   * @return bool
   *   TRUE if blocked.
   */
  protected function isEntityTypeBlocked(string $entityType): bool {
    // Always block security-critical types.
    if (in_array($entityType, self::ALWAYS_BLOCKED, TRUE)) {
      return TRUE;
    }
    // A type Drupal keeps internal (a moderation state), as core's
    // JSON:API does: it was listed here.
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition?->isInternal()) {
      return TRUE;
    }
    // Content only. A delete took a content type, a view or a role away as
    // if it were content, past the structure tools and what they ask first;
    // core's JSON:API changes no configuration either (audit before 1.0.0).
    if ($definition !== NULL && !$definition->entityClassImplements(ContentEntityInterface::class)) {
      return TRUE;
    }

    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    $blockedTypes = $config->get('blocked_entity_types') ?? [];
    if (in_array($entityType, $blockedTypes, TRUE)) {
      return TRUE;
    }
    // The allowlist holds for every call, not only for discovery: with
    // "node" only, terms and files were listed and written.
    $allowedTypes = $config->get('allowed_entity_types') ?? [];
    return $allowedTypes !== [] && !in_array($entityType, $allowedTypes, TRUE);
  }

  /**
   * Serialize an entity to a simple array.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   *
   * @return array
   *   Serialized entity data.
   */
  protected function serializeEntity(ContentEntityInterface $entity): array {
    $data = [
      'entity_type' => $entity->getEntityTypeId(),
      'bundle' => $entity->bundle(),
      'id' => $entity->id(),
      'uuid' => $entity->uuid(),
      'label' => $entity->label(),
    ];

    // Add common fields.
    if ($entity->hasField('status')) {
      $data['status'] = (bool) $entity->get('status')->value;
    }
    if ($entity->hasField('created')) {
      $data['created'] = $entity->get('created')->value;
    }
    if ($entity->hasField('changed')) {
      $data['changed'] = $entity->get('changed')->value;
    }

    // Add all field values (simplified).
    $config = $this->configFactory->get('mcp_tools_jsonapi.settings');
    $includeRelationships = $config->get('include_relationships') ?? FALSE;

    foreach ($entity->getFields() as $fieldName => $field) {
      // Skip base fields we already included.
      if (in_array($fieldName, [
        'uuid', 'id', 'type', 'bundle', 'status',
        'created', 'changed', 'langcode', 'default_langcode',
      ])) {
        continue;
      }

      // A field the user may not see is not given out.
      if (!$field->access('view', $this->currentUser)) {
        continue;
      }

      $fieldDef = $field->getFieldDefinition();
      $fieldType = $fieldDef->getType();

      // Skip entity reference fields unless configured to include.
      if (!$includeRelationships && str_starts_with($fieldType, 'entity_reference')) {
        continue;
      }

      // Get field value.
      $value = $field->getValue();
      if (!empty($value)) {
        // Simplify single-value fields.
        if (count($value) === 1 && isset($value[0]['value'])) {
          $data['fields'][$fieldName] = $value[0]['value'];
        }
        elseif (count($value) === 1 && isset($value[0]['target_id'])) {
          $data['fields'][$fieldName] = $value[0]['target_id'];
        }
        else {
          $data['fields'][$fieldName] = $value;
        }
      }
    }

    return $data;
  }

  /**
   * Get bundle label.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $bundle
   *   Bundle ID.
   *
   * @return string|null
   *   Bundle label or NULL.
   */
  protected function getBundleLabel(string $entityType, string $bundle): ?string {
    try {
      $entityTypeDef = $this->entityTypeManager->getDefinition($entityType);
      $bundleEntityType = $entityTypeDef->getBundleEntityType();
      if ($bundleEntityType) {
        $bundleEntity = $this->entityTypeManager->getStorage($bundleEntityType)->load($bundle);
        if ($bundleEntity) {
          return (string) $bundleEntity->label();
        }
      }
    }
    catch (\Exception $e) {
      // Ignore.
    }
    return NULL;
  }

}
