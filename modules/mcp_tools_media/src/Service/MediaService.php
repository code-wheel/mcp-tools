<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_media\Service;

use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\RevisionLogInterface;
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
use Drupal\media\Entity\Media;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\WhereUsed;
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
   * Folders at the top of a stream that Drupal writes itself.
   *
   * Image derivatives, CSS and JavaScript aggregates, compiled PHP and
   * interface translations; "config_*" holds configuration.
   */
  private const DRUPALS_DIRECTORIES = ['styles', 'css', 'js', 'php', 'translations'];

  /**
   * What a caller is told of such a folder.
   */
  public const DRUPALS_DIRECTORY_ERROR = 'Invalid directory: Drupal writes styles, css, js, php, translations and config_* itself. Use another folder, for example public://mcp-uploads. Nothing was saved.';

  /**
   * Whether a stream wrapper directory is inside one of Drupal's own.
   */
  public static function isDrupalsDirectory(string $directory): bool {
    $top = strtolower(explode('/', ltrim((string) substr($directory, (int) strpos($directory, '://') + 3), '/'))[0]);
    return in_array($top, self::DRUPALS_DIRECTORIES, TRUE) || str_starts_with($top, 'config_');
  }

  /**
   * The extensions an upload may have: images, documents, audio and video.
   *
   * No markup that a browser runs: not html, xhtml, svg, xml or js.
   */
  protected const ALLOWED_UPLOAD_EXTENSIONS = [
    'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif',
    // Core's document and audio fields take these too.
    'pdf', 'txt', 'csv', 'rtf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    'odt', 'ods', 'odp', 'odf', 'odg', 'fodt', 'fods', 'fodp', 'fodg', 'key', 'numbers', 'pages',
    'mp3', 'm4a', 'aac', 'ogg', 'wav', 'mp4', 'm4v', 'mov', 'webm',
  ];

  /**
   * The upload extensions a text editor's image upload takes.
   */
  protected const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected TimeInterface $time,
    protected ?McpClientBridge $clientBridge = NULL,
    protected ?EntityDisplayRepositoryInterface $displayRepository = NULL,
    protected ?AccountInterface $currentUser = NULL,
    protected ?WhereUsed $whereUsed = NULL,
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
   * What uses a media item: see WhereUsed::of().
   *
   * @param \Drupal\media\MediaInterface $media
   *   The media item.
   * @param int $limit
   *   How many to name.
   *
   * @return array{count: int, capped: bool, hidden: int, items: list<array<string, mixed>>}
   *   What WhereUsed::of() gives; nothing where the service is not given.
   */
  public function usedBy(MediaInterface $media, int $limit = 20): array {
    return $this->whereUsed?->of($media, $limit) ?? ['count' => 0, 'capped' => FALSE, 'hidden' => 0, 'items' => []];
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

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('media_type')) !== NULL) {
      return $denied;
    }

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

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($mediaType, 'delete')) !== NULL) {
      return $denied;
    }

    try {
      $label = $mediaType->label();
      // What Drupal deletes with the type beyond its own fields and
      // displays. Asked before the delete.
      $dependents = ConfigDependents::of($mediaType);
      $mediaType->delete();

      $this->auditLogger->logSuccess('delete_media_type', 'media_type', $id, ['label' => $label] + ConfigDependents::names($dependents));

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'label' => $label,
          'message' => "Media type '$label' deleted successfully." . ConfigDependents::after($dependents),
        ] + ConfigDependents::names($dependents),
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
      if (self::isDrupalsDirectory($directory)) {
        return ['success' => FALSE, 'error' => self::DRUPALS_DIRECTORY_ERROR];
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

      // The kinds of file a media item holds, and no other: a list of what
      // not to take let .html, .svg, .xml and .js through, saved for good
      // in public:// and served from the site's own address (stored script).
      $extension = strtolower((string) pathinfo($safeFilename, PATHINFO_EXTENSION));
      if (!in_array($extension, self::ALLOWED_UPLOAD_EXTENSIONS, TRUE)) {
        return [
          'success' => FALSE,
          'error' => ($extension === '' ? 'A file needs an extension.' : "File extension '$extension' is not taken for uploads.")
            . ' Taken: ' . implode(', ', self::ALLOWED_UPLOAD_EXTENSIONS) . '.',
          'code' => 'INVALID_FILE_TYPE',
        ];
      }
      // Drupal's access, as on the site (EntityAccess): a way the site
      // takes such a file from this user.
      if (($denied = $this->uploadDenied($extension)) !== NULL) {
        return $denied;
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
      $left = $this->whereUsed?->left($media) ?? WhereUsed::NOTHING;
      $media->delete();

      $this->auditLogger->logSuccess('delete_media', 'media', (string) $mid, [
        'name' => $name,
        'bundle' => $bundle,
        'used_by_count' => $left['used_by_count'],
        'goes_with_it' => $left['goes_with_it'],
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'mid' => $mid,
          'name' => $name,
          'bundle' => $bundle,
          'used_by' => $left['used_by'],
          'used_by_count' => $left['used_by_count'],
          'goes_with_it' => $left['goes_with_it'],
          'message' => $left['sentence'] === ''
            ? "Media '$name' deleted successfully. No content used it."
            : "Media '$name' deleted. " . $left['sentence'],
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
    // The image goes to the client's model, and its field is written: the
    // user sees the item, in this language, and may edit the field. Update
    // access alone sent an image the user may not see (audit of
    // 1.0.0-beta43).
    if (($denied = EntityAccess::denied($media, 'view') ?? EntityAccess::fieldsDenied($media, [$sourceField])) !== NULL) {
      return $denied;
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

  /**
   * The refusal when the site takes no such file from this user, or NULL.
   *
   * The ways core takes a file: a media item of some type (or "administer
   * media"), and for an image, a text format the user may use whose editor
   * takes uploaded images, as the editor's own upload asks. Nothing was
   * asked (audit of 1.0.0-beta43); media alone left out the images of a
   * text, which TextLoss sends here.
   *
   * @param string $extension
   *   The file's extension, in lower case.
   */
  public function uploadDenied(string $extension): ?array {
    if (!EntityAccess::applies() || EntityAccess::permissionDenied('administer media', 'upload') === NULL) {
      return NULL;
    }
    foreach (array_keys($this->entityTypeManager->getStorage('media_type')->loadMultiple()) as $type) {
      if (EntityAccess::createDenied('media', (string) $type) === NULL) {
        return NULL;
      }
    }
    if (in_array($extension, self::IMAGE_EXTENSIONS, TRUE) && $this->entityTypeManager->hasDefinition('editor')) {
      $formats = $this->entityTypeManager->getStorage('filter_format');
      foreach ($this->entityTypeManager->getStorage('editor')->loadMultiple() as $editor) {
        $format = $formats->load($editor->id());
        if (!empty($editor->getImageUploadSettings()['status']) && $format !== NULL && $format->access('use')) {
          return NULL;
        }
      }
    }
    return [
      'success' => FALSE,
      'error' => 'This user may make no media item' . (in_array($extension, self::IMAGE_EXTENSIONS, TRUE) ? ', and may use no text format whose editor takes uploaded images' : '') . ': the site takes no such file from them.',
      'code' => 'ACCESS_DENIED',
    ];
  }

}
