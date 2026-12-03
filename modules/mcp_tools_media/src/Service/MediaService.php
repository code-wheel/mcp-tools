<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_media\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\media\MediaInterface;
use Mcp\Schema\Content\ImageContent;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\layout_builder\InlineBlockUsageInterface;
use Drupal\media\Entity\Media;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\MediaTypeBuilder;
use Drupal\mcp_tools\Service\McpClientBridge;

/**
 * Service for media management operations.
 */
class MediaService {

  /**
   * Maximum decoded upload size for base64 uploads (10 MiB).
   */
  private const MAX_UPLOAD_BYTES = 10485760;

  /**
   * Extensions blocked from being written to file directories.
   *
   * This prevents accidental code execution on misconfigured servers.
   */
  private const BLOCKED_UPLOAD_EXTENSIONS = [
    'php',
    'php3',
    'php4',
    'php5',
    'phtml',
    'phar',
    'cgi',
    'pl',
    'py',
    'sh',
    'exe',
    'bat',
    'cmd',
    'com',
    'msi',
    'jsp',
    'asp',
    'aspx',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected TimeInterface $time,
    protected ?McpClientBridge $clientBridge = NULL,
    protected ?EntityDisplayRepositoryInterface $displayRepository = NULL,
    protected ?AccountInterface $currentUser = NULL,
    protected ?EntityFieldManagerInterface $entityFieldManager = NULL,
    protected ?InlineBlockUsageInterface $inlineBlockUsage = NULL,
  ) {}

  /**
   * Whose a file is that a tool call makes: the user of the call.
   *
   * Drupal gives a file no owner by itself. A file made here belonged to
   * nobody (uid 0), so the person who uploaded it was not its owner: on a
   * private file that is who may see it before something uses it.
   */
  public function uploaderId(): int {
    return (int) ($this->currentUser?->id() ?? 0);
  }

  /**
   * How much content is looked at to say where an item is used.
   *
   * An item a whole site uses (a logo) must not load the whole site: each
   * search stops here, and no more than this many pieces are loaded.
   */
  private const USAGE_CAP = 500;

  /**
   * What uses a media item: content that points at it or embeds it.
   *
   * Looked for in every field that points at media (core's reference
   * field, Entity Reference Revisions, any type that names its target the
   * same way), in formatted text (an embed names the item by its UUID) and
   * in link fields. What is
   * live is looked at, and revisions newer than what is live: a draft that
   * waits goes live later with a hole in it. Older revisions are not.
   *
   * What is found inside a paragraph is reported as the content the
   * paragraph is in, when that content still holds the paragraph. A block
   * of a page's layout is reported as the page.
   *
   * Content this user may not see is counted and not listed (where the
   * tools follow entity access): its id would say that it is there.
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item.
   * @param int $limit
   *   How many to name.
   *
   * @return array{count: int, capped: bool, hidden: int, items: list<array{entity_type: string, id: int|string, label: string, field: string, draft: bool}>}
   *   count: how many pieces of content use it, "at least" when capped.
   *   hidden: how many of them this user may not see. items: the first of
   *   those the user may see; draft is TRUE where only a draft uses it.
   */
  public function usedBy(MediaInterface $media, int $limit = 20): array {
    $nothing = ['count' => 0, 'capped' => FALSE, 'hidden' => 0, 'items' => []];
    if ($this->entityFieldManager === NULL) {
      return $nothing;
    }
    $capped = FALSE;
    // What is live: "type:id" => [type, id, field]. And the newest revision
    // that uses the item, for content it is not live in.
    $live = [];
    $newest = [];
    foreach ($this->usageSearches($media) as [$entityTypeId, $field, $column, $value, $operator]) {
      try {
        $storage = $this->entityTypeManager->getStorage($entityTypeId);
        $type = $this->entityTypeManager->getDefinition($entityTypeId);
        $ids = $storage->getQuery()->accessCheck(FALSE)->condition($column, $value, $operator)->range(0, self::USAGE_CAP + 1)->execute();
        $capped = $capped || count($ids) > self::USAGE_CAP;
        foreach ($ids as $id) {
          $live["$entityTypeId:$id"] ??= [$entityTypeId, $id, $field];
        }
        if ($type->isRevisionable()) {
          $revisions = $storage->getQuery()->accessCheck(FALSE)->allRevisions()->condition($column, $value, $operator)
            ->sort((string) $type->getKey('revision'), 'DESC')->range(0, self::USAGE_CAP + 1)->execute();
          $capped = $capped || count($revisions) > self::USAGE_CAP;
          foreach ($revisions as $revisionId => $id) {
            if (!isset($newest[$entityTypeId][$id]) || $revisionId > $newest[$entityTypeId][$id][0]) {
              $newest[$entityTypeId][$id] = [$revisionId, $field];
            }
          }
        }
      }
      catch (\Throwable) {
        // A field of an entity type that cannot be asked this way.
        continue;
      }
    }

    // A draft: a revision that uses the item and is newer than what is
    // live, of content that does not use it live. Asked of each revision,
    // not of the newest one only: with more than one language the newest
    // revision may be another language's.
    $hits = [];
    foreach ($live as $key => [$entityTypeId, $id, $field]) {
      $hits[$key] = [$entityTypeId, $id, $field, NULL];
    }
    foreach ($newest as $entityTypeId => $byId) {
      $waiting = array_filter($byId, static fn($id): bool => !isset($live["$entityTypeId:$id"]), ARRAY_FILTER_USE_KEY);
      if ($waiting === []) {
        continue;
      }
      try {
        $type = $this->entityTypeManager->getDefinition($entityTypeId);
        $defaults = array_flip($this->entityTypeManager->getStorage($entityTypeId)->getQuery()->accessCheck(FALSE)
          ->condition((string) $type->getKey('id'), array_keys($waiting), 'IN')->execute());
      }
      catch (\Throwable) {
        continue;
      }
      foreach ($waiting as $id => [$revisionId, $field]) {
        if (isset($defaults[$id]) && $revisionId > $defaults[$id]) {
          $hits["$entityTypeId:$id"] = [$entityTypeId, $id, $field, $revisionId];
        }
      }
    }

    $items = [];
    $hidden = [];
    $loaded = 0;
    foreach ($hits as [$entityTypeId, $id, $field, $draftRevision]) {
      if (++$loaded > self::USAGE_CAP) {
        $capped = TRUE;
        break;
      }
      $storage = $this->entityTypeManager->getStorage($entityTypeId);
      $entity = $draftRevision !== NULL && $storage instanceof RevisionableStorageInterface ? $storage->loadRevision($draftRevision) : $storage->load($id);
      $draft = $draftRevision !== NULL;
      $entity = $entity !== NULL ? $this->holder($entity, $draft) : NULL;
      if ($entity === NULL) {
        continue;
      }
      $key = $entity->getEntityTypeId() . ':' . $entity->id();
      if (EntityAccess::denied($entity, 'view') !== NULL) {
        $hidden[$key] = TRUE;
        continue;
      }
      // Live through one field or paragraph is live, whatever a draft
      // holds through another.
      $items[$key] = [
        'entity_type' => $entity->getEntityTypeId(),
        'id' => $entity->id(),
        'label' => (string) $entity->label(),
        'field' => $items[$key]['field'] ?? $field,
        'draft' => ($items[$key]['draft'] ?? TRUE) && $draft,
      ];
    }
    $hidden = array_diff_key($hidden, $items);
    return [
      'count' => count($items) + count($hidden),
      'capped' => $capped,
      'hidden' => count($hidden),
      'items' => array_slice(array_values($items), 0, $limit),
    ];
  }

  /**
   * The count as words: "12 pieces of content (3 of them you may not see)".
   *
   * @param array{count: int, capped: bool, hidden: int} $usage
   *   What usedBy() found.
   */
  public static function usageWords(array $usage): string {
    $words = ($usage['capped'] ? 'At least ' : '') . $usage['count'] . ($usage['count'] === 1 ? ' piece of content' : ' pieces of content');
    return $usage['hidden'] > 0 ? "$words ({$usage['hidden']} of them you may not see)" : $words;
  }

  /**
   * Where a use of a media item is looked for.
   *
   * @return list<array{0: string, 1: string, 2: string, 3: mixed, 4: string}>
   *   Entity type, field, the column to ask, the value, the operator.
   */
  private function usageSearches(MediaInterface $media): array {
    $searches = [];
    try {
      // Every field whose storage says it points at media, of whatever
      // field type: core's reference field, Entity Reference Revisions,
      // and any other that names its target the same way.
      foreach ($this->entityFieldManager->getFieldMap() as $entityTypeId => $fields) {
        $storages = $this->entityFieldManager->getFieldStorageDefinitions($entityTypeId);
        foreach (array_keys($fields) as $field) {
          if (isset($storages[$field]) && $storages[$field]->getSetting('target_type') === 'media') {
            $searches[] = [$entityTypeId, $field, "$field.target_id", $media->id(), '='];
          }
        }
      }
      foreach (['text', 'text_long', 'text_with_summary'] as $type) {
        foreach ($this->entityFieldManager->getFieldMapByFieldType($type) as $entityTypeId => $fields) {
          foreach (array_keys($fields) as $field) {
            $searches[] = [$entityTypeId, $field, "$field.value", $media->uuid(), 'CONTAINS'];
            if ($type === 'text_with_summary') {
              $searches[] = [$entityTypeId, $field, "$field.summary", $media->uuid(), 'CONTAINS'];
            }
          }
        }
      }
      foreach ($this->entityFieldManager->getFieldMapByFieldType('link') as $entityTypeId => $fields) {
        foreach (array_keys($fields) as $field) {
          $searches[] = [$entityTypeId, $field, "$field.uri", 'entity:media/' . $media->id(), '='];
        }
      }
    }
    catch (\Throwable) {
      // A field map that names something that is gone: what was found so
      // far is searched.
    }
    return $searches;
  }

  /**
   * The content a person knows a use by: the page a paragraph is in.
   *
   * A paragraph that its page no longer holds stays in the database when it
   * is taken off the page. It is no use of the item: NULL then.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   What uses the item.
   * @param bool $draft
   *   Set to TRUE where only a draft of the content holds it.
   */
  private function holder(EntityInterface $entity, bool &$draft): ?EntityInterface {
    // A block of a page's layout (Layout Builder keeps it as a block of its
    // own, and knows the page): the page. A block of the library is itself.
    if ($entity->getEntityTypeId() === 'block_content' && $this->inlineBlockUsage !== NULL) {
      $usage = $this->inlineBlockUsage->getUsage($entity->id());
      $page = is_object($usage) && $this->entityTypeManager->hasDefinition((string) $usage->layout_entity_type)
        ? $this->entityTypeManager->getStorage((string) $usage->layout_entity_type)->load($usage->layout_entity_id)
        : NULL;
      if ($page !== NULL) {
        return $page;
      }
    }
    for ($depth = 0; $depth < 10 && method_exists($entity, 'getParentEntity'); $depth++) {
      $parent = $entity->getParentEntity();
      $field = $entity->hasField('parent_field_name') ? (string) $entity->get('parent_field_name')->value : '';
      if (!$parent instanceof FieldableEntityInterface || $field === '' || !$parent->hasField($field)) {
        return NULL;
      }
      $holds = static fn(FieldableEntityInterface $host): bool => in_array((string) $entity->id(), array_map('strval', array_column($host->get($field)->getValue(), 'target_id')), TRUE);
      if (!$holds($parent)) {
        $storage = $this->entityTypeManager->getStorage($parent->getEntityTypeId());
        $latest = $storage instanceof RevisionableStorageInterface ? $storage->loadRevision((int) $storage->getLatestRevisionId($parent->id())) : NULL;
        if (!$latest instanceof FieldableEntityInterface || !$latest->hasField($field) || !$holds($latest)) {
          return NULL;
        }
        $parent = $latest;
        $draft = TRUE;
      }
      $entity = $parent;
    }
    return $entity;
  }

  /**
   * Create a new media type.
   */
  public function createMediaType(string $id, string $label, string $sourcePlugin): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $existingType = $this->entityTypeManager->getStorage('media_type')->load($id);
    if ($existingType) {
      return ['success' => FALSE, 'error' => "Media type '$id' already exists."];
    }

    // Drupal calls these two sources audio_file and video_file. The tool
    // used to document the short names, so they stay accepted.
    $sourcePlugin = ['audio' => 'audio_file', 'video' => 'video_file'][$sourcePlugin] ?? $sourcePlugin;

    try {
      // The type, its source field and the displays, as the media type form
      // makes them; undone when a step fails.
      $mediaType = MediaTypeBuilder::create($this->entityTypeManager, $this->displayRepository, $id, $label, $sourcePlugin);

      $this->auditLogger->logSuccess('create_media_type', 'media_type', $id, [
        'label' => $label,
        'source_plugin' => $sourcePlugin,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'label' => $label,
          'source_plugin' => $sourcePlugin,
          'source_field' => $mediaType->get('source_configuration')['source_field'] ?? NULL,
          'message' => "Media type '$label' created successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_media_type', 'media_type', $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to create media type: ' . $e->getMessage()];
    }
  }

  /**
   * Delete a media type.
   */
  public function deleteMediaType(string $id): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $mediaType = $this->entityTypeManager->getStorage('media_type')->load($id);
    if (!$mediaType) {
      return [
        'success' => FALSE,
        'error' => "Media type '$id' not found."
          . " Use mcp_list_media_types to see available types.",
      ];
    }

    // Check if any media entities use this type.
    // SECURITY NOTE: accessCheck(FALSE) is intentional here.
    // This is a system-level count query to prevent deleting media types
    // that still have content. We need to count ALL media entities,
    // not just those the current user can access.
    $mediaCount = $this->entityTypeManager->getStorage('media')
      ->getQuery()
      ->condition('bundle', $id)
      ->accessCheck(FALSE)
      ->count()
      ->execute();

    if ($mediaCount > 0) {
      return [
        'success' => FALSE,
        'error' => "Cannot delete media type '$id': $mediaCount media entities still use this type.",
      ];
    }
    // What the trash holds does not show in that count.
    $trashed = ContentAtStake::onlyInTrash($this->entityTypeManager, 'media', ['bundle' => $id], (int) $mediaCount);
    if ($trashed > 0) {
      return [
        'success' => FALSE,
        'error' => "Cannot delete media type '$id': $trashed media entities of this type are in the trash. A person has to restore them or empty the trash first.",
      ];
    }

    try {
      $label = $mediaType->label();
      $mediaType->delete();

      $this->auditLogger->logSuccess('delete_media_type', 'media_type', $id, ['label' => $label]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'label' => $label,
          'message' => "Media type '$label' deleted successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_media_type', 'media_type', $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to delete media type: ' . $e->getMessage()];
    }
  }

  /**
   * Upload a file from base64 data.
   */
  public function uploadFile(string $filename, string $data, string $directory = 'public://mcp-uploads'): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    try {
      // Validate directory to prevent path traversal.
      // Only allow public:// and private://.
      if (!preg_match('/^(public|private):\/\/[a-zA-Z0-9_\-\/]+$/', $directory)
        || str_contains($directory, '..')
      ) {
        return [
          'success' => FALSE,
          'error' => 'Invalid directory. Only public:// and private:// stream wrappers allowed.',
        ];
      }

      // Support data URIs (data:*;base64,...) by stripping the prefix.
      if (str_starts_with($data, 'data:') && str_contains($data, 'base64,')) {
        $data = substr($data, (int) strpos($data, 'base64,') + 7);
      }

      // Reject large payloads before decoding to avoid memory exhaustion.
      $estimatedBytes = (int) floor(strlen($data) * 0.75);
      if ($estimatedBytes > self::MAX_UPLOAD_BYTES) {
        return [
          'success' => FALSE,
          'error' => 'Upload too large. Maximum size is ' . self::MAX_UPLOAD_BYTES . ' bytes.',
          'code' => 'PAYLOAD_TOO_LARGE',
        ];
      }

      // Decode base64 data.
      $decodedData = base64_decode($data, TRUE);
      if ($decodedData === FALSE) {
        return ['success' => FALSE, 'error' => 'Invalid base64 data provided.'];
      }

      if (strlen($decodedData) > self::MAX_UPLOAD_BYTES) {
        return [
          'success' => FALSE,
          'error' => 'Upload too large. Maximum size is ' . self::MAX_UPLOAD_BYTES . ' bytes.',
          'code' => 'PAYLOAD_TOO_LARGE',
        ];
      }

      // Ensure directory exists.
      $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

      // Sanitize filename.
      $safeFilename = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
      $safeFilename = (string) $safeFilename;

      if ($safeFilename === '' || str_starts_with($safeFilename, '.')) {
        return ['success' => FALSE, 'error' => 'Invalid filename.'];
      }

      $extension = strtolower((string) pathinfo($safeFilename, PATHINFO_EXTENSION));
      if ($extension !== '' && in_array($extension, self::BLOCKED_UPLOAD_EXTENSIONS, TRUE)) {
        return [
          'success' => FALSE,
          'error' => "File extension '$extension' is not allowed for uploads.",
          'code' => 'INVALID_FILE_TYPE',
        ];
      }

      $destination = $directory . '/' . $safeFilename;

      // Save the file.
      $uri = $this->fileSystem->saveData($decodedData, $destination, FileExists::Rename);

      // Create file entity.
      // Use getCurrentTime() to avoid frozen REQUEST_TIME in server mode.
      $now = $this->time->getCurrentTime();

      $file = File::create([
        'uri' => $uri,
        'filename' => $safeFilename,
        // Permanent at once, and it stays so. Drupal counts a file as used
        // only in a file or image field. A page that shows the file by its
        // URL in its text is no use Drupal knows of: made temporary, cron
        // removed such a file after six hours and the page lost its image
        // (tried on beta38, found by review, taken back 2026-12-02).
        // mcp_tools_find_orphaned_files lists what nothing uses.
        'status' => 1,
        'uid' => $this->uploaderId(),
        'created' => $now,
        'changed' => $now,
      ]);
      $file->save();

      $this->auditLogger->logSuccess('upload_file', 'file', (string) $file->id(), [
        'filename' => $safeFilename,
        'uri' => $uri,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'fid' => $file->id(),
          'uuid' => $file->uuid(),
          'filename' => $safeFilename,
          'uri' => $uri,
          'url' => $file->createFileUrl(FALSE),
          'message' => "File '$safeFilename' uploaded successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('upload_file', 'file', 'new', ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to upload file: ' . $e->getMessage()];
    }
  }

  /**
   * Create a media entity.
   */
  public function createMedia(string $bundle, string $name, mixed $sourceFieldValue): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $mediaType = $this->entityTypeManager->getStorage('media_type')->load($bundle);
    if ($mediaType && ($denied = EntityAccess::createDenied('media', $bundle)) !== NULL) {
      return $denied;
    }
    if (!$mediaType) {
      return [
        'success' => FALSE,
        'error' => "Media type '$bundle' not found."
          . " Use mcp_list_media_types to see available types.",
      ];
    }

    try {
      // Get the source field name.
      $sourceConfiguration = $mediaType->get('source_configuration');
      $sourceFieldName = $sourceConfiguration['source_field'] ?? NULL;

      if (!$sourceFieldName) {
        return ['success' => FALSE, 'error' => "Media type '$bundle' has no source field configured."];
      }

      $media = Media::create([
        'bundle' => $bundle,
        'name' => $name,
        $sourceFieldName => $sourceFieldValue,
      ]);
      // Use getCurrentTime() to avoid frozen REQUEST_TIME in server mode.
      $now = $this->time->getCurrentTime();
      $media->setCreatedTime($now);
      $media->setChangedTime($now);
      $media->save();

      $this->auditLogger->logSuccess('create_media', 'media', (string) $media->id(), [
        'name' => $name,
        'bundle' => $bundle,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'mid' => $media->id(),
          'uuid' => $media->uuid(),
          'name' => $name,
          'bundle' => $bundle,
          'message' => "Media '$name' created successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_media', 'media', 'new', ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to create media: ' . $e->getMessage()];
    }
  }

  /**
   * Delete a media entity.
   */
  public function deleteMedia(int $mid): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $media = $this->entityTypeManager->getStorage('media')->load($mid);
    if ($media && ($denied = EntityAccess::denied($media, 'delete')) !== NULL) {
      return $denied;
    }
    if (!$media) {
      return ['success' => FALSE, 'error' => "Media with ID $mid not found."];
    }

    try {
      $name = $media->getName();
      $bundle = $media->bundle();
      // Asked before the delete: Drupal deletes an item that content uses
      // and says nothing, and the content then shows nothing in its place.
      $usage = $this->usedBy($media);
      $media->delete();

      $this->auditLogger->logSuccess('delete_media', 'media', (string) $mid, [
        'name' => $name,
        'bundle' => $bundle,
        'used_by_count' => $usage['count'],
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'mid' => $mid,
          'name' => $name,
          'bundle' => $bundle,
          'used_by' => $usage['items'],
          'used_by_count' => $usage['count'],
          'message' => $usage['count'] === 0
            ? "Media '$name' deleted successfully. No content used it."
            : "Media '$name' deleted. " . self::usageWords($usage) . ' used it and now show nothing in its place: see used_by.',
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_media', 'media', (string) $mid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to delete media: ' . $e->getMessage()];
    }
  }

  /**
   * List available media types with source plugins.
   */
  public function listMediaTypes(): array {
    // Read-only operation - only requires read access.
    if (!$this->accessManager->canRead()) {
      return $this->accessManager->getReadAccessDenied();
    }

    try {
      $mediaTypes = $this->entityTypeManager->getStorage('media_type')->loadMultiple();
      $types = [];

      foreach ($mediaTypes as $mediaType) {
        $sourceConfiguration = $mediaType->get('source_configuration');
        $types[] = [
          'id' => $mediaType->id(),
          'label' => $mediaType->label(),
          'source_plugin' => $mediaType->getSource()->getPluginId(),
          'source_field' => $sourceConfiguration['source_field'] ?? NULL,
          'description' => $mediaType->getDescription(),
        ];
      }

      $this->auditLogger->logSuccess('list_media_types', 'media_type', 'all', [
        'count' => count($types),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'types' => $types,
          'count' => count($types),
          'message' => 'Found ' . count($types) . ' media type(s).',
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('list_media_types', 'media_type', 'all', ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to list media types: ' . $e->getMessage()];
    }
  }

  /**
   * Generates image alt text with the connected MCP client's own model.
   *
   * Sends the image to the client via an MCP sampling request; the client's
   * model describes it and the description is stored as the image field's
   * alt text. Requires a client that advertises the sampling capability.
   *
   * @param int $mid
   *   The media entity ID.
   * @param bool $overwrite
   *   Replace existing alt text when TRUE.
   * @param string|null $langcode
   *   The language whose alt text to write; NULL for the source language.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function generateAltText(int $mid, bool $overwrite = FALSE, ?string $langcode = NULL): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if ($this->clientBridge === NULL || !$this->clientBridge->supportsSampling()) {
      return [
        'success' => FALSE,
        'error' => 'The connected MCP client does not support sampling, which this tool uses to describe the image. Nothing was changed.',
      ];
    }

    // A new revision on the newest one, as the site's own edit form makes
    // it: the alt text was written into the revision that was there, so
    // nothing kept what the item was before.
    $media = LatestRevision::forEdit($this->entityTypeManager, 'media', $mid, $langcode);
    if ($media && ($denied = EntityAccess::denied($media, 'update')) !== NULL) {
      return $denied;
    }
    if (!$media) {
      return ['success' => FALSE, 'error' => "Media $mid not found."];
    }
    // Each language has its own alt text. Asked before the client's model
    // is: an image is not described for a language the item is not in.
    if ($langcode !== NULL) {
      if (!$media instanceof TranslatableInterface || !$media->hasTranslation($langcode)) {
        $has = $media instanceof TranslatableInterface ? implode(', ', array_keys($media->getTranslationLanguages())) : (string) $media->language()->getId();
        return [
          'success' => FALSE,
          'error' => "Media $mid has no translation in '$langcode' (it is in: $has). Translate it first, or leave langcode out for the source language. Nothing was changed.",
        ];
      }
      $media = $media->getTranslation($langcode);
    }

    $sourceField = $media->getSource()->getConfiguration()['source_field'] ?? NULL;
    if (!$sourceField || !$media->hasField($sourceField) || $media->get($sourceField)->isEmpty()) {
      return ['success' => FALSE, 'error' => "Media $mid has no image source field."];
    }
    // An image field that is not translated is one for every language:
    // written as the German alt text, it became every language's.
    if ($langcode !== NULL && !$media->getFieldDefinition($sourceField)->isTranslatable()) {
      return [
        'success' => FALSE,
        'error' => "On this site the image of a '{$media->bundle()}' media item is the same in every language, and so is its alt text: there is no '$langcode' alt text of its own. Leave langcode out to write the one alt text. Nothing was changed.",
      ];
    }
    $item = $media->get($sourceField)->first();
    if (!isset($item->alt) && !array_key_exists('alt', $item->getValue() + ['alt' => NULL])) {
      return ['success' => FALSE, 'error' => "Media $mid is not an image with alt text support."];
    }

    $existingAlt = trim((string) ($item->alt ?? ''));
    if ($existingAlt !== '' && !$overwrite) {
      return [
        'success' => FALSE,
        'error' => "Media $mid already has alt text ('$existingAlt'). Pass overwrite: true to replace it.",
      ];
    }

    $file = $item->entity;
    if (!$file) {
      return ['success' => FALSE, 'error' => "Media $mid image file is missing."];
    }
    $uri = $file->getFileUri();
    $realpath = $this->fileSystem->realpath($uri);
    $size = $realpath ? filesize($realpath) : 0;
    if (!$realpath || $size === 0 || $size > 4 * 1024 * 1024) {
      return ['success' => FALSE, 'error' => 'Image file unreadable or larger than 4 MB.'];
    }

    $imageContent = new ImageContent(
      base64_encode((string) file_get_contents($realpath)),
      (string) $file->getMimeType(),
    );

    $alt = $this->clientBridge->sample($imageContent, 200);
    if ($alt === NULL) {
      return ['success' => FALSE, 'error' => 'The client did not return a description.'];
    }
    $alt = mb_substr(preg_replace('/\s+/', ' ', $alt), 0, 512);

    try {
      $item->alt = $alt;
      if ($media instanceof RevisionLogInterface) {
        // With no user of the call (a server started without one) the
        // revision keeps the author Drupal gives it.
        if ($this->uploaderId() > 0) {
          $media->setRevisionUserId($this->uploaderId());
        }
        $media->setRevisionCreationTime($this->time->getCurrentTime());
        $media->setRevisionLogMessage('Alt text written via MCP Tools');
      }
      $media->save();
      $live = !$media instanceof RevisionableInterface || $media->isDefaultRevision();
      $this->auditLogger->logSuccess('generate_alt_text', 'media', (string) $mid, [
        'overwrite' => $overwrite,
        'language' => $media->language()->getId(),
        'live' => $live,
      ]);
      return [
        'success' => TRUE,
        'data' => [
          'mid' => $mid,
          'alt' => $alt,
          'language' => $media->language()->getId(),
          'message' => $live ? "Alt text set on media $mid." : "Alt text set on a draft of media $mid. It is not live: the draft waits for a person to publish it.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('generate_alt_text', 'media', (string) $mid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to save alt text: ' . $e->getMessage()];
    }
  }

}
