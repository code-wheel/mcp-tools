<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Service;

use Drupal\field\FieldConfigInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\SummaryType;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\node\NodePreviewMode;

/**
 * Service for managing content types.
 */
class ContentTypeService {

  /**
   * The most content a forced delete removes in one call.
   */
  public const FORCE_BATCH = 200;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ?FieldTypePluginManagerInterface $fieldTypeManager = NULL,
  ) {}

  /**
   * List all content types.
   *
   * @return array
   *   Result with list of content types.
   */
  public function listContentTypes(): array {
    try {
      $nodeTypes = $this->entityTypeManager->getStorage('node_type')->loadMultiple();
      $types = [];

      foreach ($nodeTypes as $nodeType) {
        // Count fields for this bundle.
        $fieldDefinitions = $this->entityFieldManager
          ->getFieldDefinitions('node', $nodeType->id());
        // Filter to only configurable fields (exclude base fields).
        $customFields = array_filter($fieldDefinitions, function ($field) {
          return $field instanceof FieldConfigInterface;
        });

        // Count the content of this type its user may see: not how much is
        // hidden from them.
        $query = $this->entityTypeManager->getStorage('node')
          ->getQuery()
          ->accessCheck(EntityAccess::applies())
          ->condition('type', $nodeType->id());
        EntityAccess::onlyVisibleNodes($query);
        $contentCount = $query->count()->execute();

        $types[] = [
          'id' => $nodeType->id(),
          'label' => $nodeType->label(),
          'description' => $nodeType->getDescription() ?: '',
          'field_count' => count($customFields),
          'content_count' => (int) $contentCount,
        ];
      }

      // Sort by label.
      usort($types, fn($a, $b) => strcasecmp($a['label'], $b['label']));

      return [
        'success' => TRUE,
        'data' => [
          'types' => $types,
          'total' => count($types),
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to list content types: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Get detailed content type information including fields.
   *
   * @param string $id
   *   Content type machine name.
   *
   * @return array
   *   Result with content type details and fields.
   */
  public function getContentType(string $id): array {
    try {
      $nodeType = $this->entityTypeManager->getStorage('node_type')->load($id);

      if (!$nodeType) {
        return [
          'success' => FALSE,
          'error' => "Content type '$id' not found.",
        ];
      }

      // Get field definitions.
      $fieldDefinitions = $this->entityFieldManager
        ->getFieldDefinitions('node', $id);

      $fields = [];
      foreach ($fieldDefinitions as $fieldName => $field) {
        // Include configurable fields only.
        if ($field instanceof FieldConfigInterface) {
          $fieldInfo = [
            'name' => $fieldName,
            'label' => $field->getLabel(),
            'type' => $field->getType(),
            'required' => $field->isRequired(),
            'description' => $field->getDescription() ?: '',
            'cardinality' => $field->getFieldStorageDefinition()->getCardinality(),
          ];

          // Add type-specific info.
          $storageSettings = $field->getFieldStorageDefinition()->getSettings();
          $fieldSettings = $field->getSettings();

          // For entity references, show target info.
          if ($field->getType() === 'entity_reference') {
            $fieldInfo['target_type'] = $storageSettings['target_type'] ?? NULL;
            $fieldInfo['target_bundles'] = $fieldSettings['handler_settings']['target_bundles'] ?? [];
          }

          // For list fields, show allowed values.
          if (in_array($field->getType(), ['list_string', 'list_integer', 'list_float'])) {
            $fieldInfo['allowed_values'] = $storageSettings['allowed_values'] ?? [];
          }

          // For text fields, show max length.
          if (isset($storageSettings['max_length'])) {
            $fieldInfo['max_length'] = $storageSettings['max_length'];
          }

          $fields[] = $fieldInfo;
        }
      }

      // Sort fields by name.
      usort($fields, fn($a, $b) => strcasecmp($a['name'], $b['name']));

      return [
        'success' => TRUE,
        'data' => [
          'id' => $nodeType->id(),
          'label' => $nodeType->label(),
          'description' => $nodeType->getDescription() ?: '',
          'new_revision' => $nodeType->shouldCreateNewRevision(),
          'display_submitted' => $nodeType->displaySubmitted(),
          'fields' => $fields,
          'field_count' => count($fields),
          'admin_path' => "/admin/structure/types/manage/$id",
          'add_content_path' => "/node/add/$id",
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to get content type: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Create a new content type.
   *
   * @param string $id
   *   Machine name (lowercase, underscores).
   * @param string $label
   *   Human-readable name.
   * @param array $options
   *   Optional settings: description, help, new_revision, preview_mode,
   *   display_submitted, create_body.
   *
   * @return array
   *   Result with success status and data or error.
   */
  public function createContentType(string $id, string $label, array $options = []): array {
    if (!$this->accessManager->canWrite('structure')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Validate machine name.
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
      return [
        'success' => FALSE,
        'error' => 'Invalid machine name. Use lowercase letters, numbers, and underscores. Must start with a letter.',
      ];
    }

    if (strlen($id) > 32) {
      return [
        'success' => FALSE,
        'error' => 'Machine name must be 32 characters or less.',
      ];
    }

    // Check if content type already exists.
    $existing = $this->entityTypeManager->getStorage('node_type')->load($id);
    if ($existing) {
      return [
        'success' => FALSE,
        'error' => "Content type '$id' already exists.",
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('node_type')) !== NULL) {
      return $denied;
    }

    try {
      $nodeType = $this->entityTypeManager->getStorage('node_type')->create([
        'type' => $id,
        'name' => $label,
        // No value is NULL: Drupal's schema refuses an empty text here.
        'description' => ($options['description'] ?? '') !== '' ? $options['description'] : NULL,
        'help' => ($options['help'] ?? '') !== '' ? $options['help'] : NULL,
        'new_revision' => $options['new_revision'] ?? TRUE,
        'preview_mode' => $options['preview_mode'] ?? NodePreviewMode::Optional->value,
        'display_submitted' => $options['display_submitted'] ?? TRUE,
      ]);

      $nodeType->save();

      // Create body field if requested (default TRUE).
      if ($options['create_body'] ?? TRUE) {
        try {
          $this->createBodyField($id);
        }
        catch (\Throwable $e) {
          // All of it or none: the answer said it was not made, and a second
          // try was told that it was there.
          $nodeType->delete();
          throw new \RuntimeException('its body field could not be made, so the type was not kept. ' . $e->getMessage(), 0, $e);
        }
      }

      $this->auditLogger->logSuccess('create_content_type', 'node_type', $id, [
        'label' => $label,
        'options' => $options,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'label' => $label,
          'message' => "Content type '$label' ($id) created successfully.",
          'admin_path' => "/admin/structure/types/manage/$id",
          'add_content_path' => "/node/add/$id",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_content_type', 'node_type', $id, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to create content type: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Delete a content type.
   *
   * @param string $id
   *   Content type machine name.
   * @param bool $force
   *   If TRUE, delete even if content exists (dangerous!).
   *
   * @return array
   *   Result with success status.
   */
  public function deleteContentType(string $id, bool $force = FALSE): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $nodeType = $this->entityTypeManager->getStorage('node_type')->load($id);

    if (!$nodeType) {
      return [
        'success' => FALSE,
        'error' => "Content type '$id' not found.",
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): before any
    // count, which a refused caller is not told.
    if (($denied = EntityAccess::denied($nodeType, 'delete')) !== NULL) {
      return $denied;
    }

    // Check for existing content.
    // SECURITY NOTE: accessCheck(FALSE) is intentional here.
    // This is a system-level count query for content type deletion safety.
    // We need to count ALL nodes of this type, not just those the current
    // user can access, to prevent accidental data loss.
    $contentCount = $this->entityTypeManager->getStorage('node')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $id)
      ->count()
      ->execute();

    if ($contentCount > 0 && !$force) {
      return [
        'success' => FALSE,
        'error' => "Content type '$id' has $contentCount nodes. Delete content first or use force=true (dangerous!).",
        'content_count' => (int) $contentCount,
      ];
    }
    // What the trash holds does not show in that count, and force does not
    // reach it. Deleting the type would leave what a person can still
    // restore without its type.
    $trashed = ContentAtStake::onlyInTrash($this->entityTypeManager, 'node', ['type' => $id], (int) $contentCount);
    if ($trashed > 0) {
      return [
        'success' => FALSE,
        'error' => "Content type '$id' has $trashed nodes in the trash. Nothing was deleted. A person has to restore them or empty the trash first: force does not reach the trash.",
        'trashed_count' => $trashed,
      ];
    }
    // With force the content goes too, and with any type its comment
    // fields take the comments of every type: not in config-only mode. The
    // count has drafts and the trash too.
    if (($refusal = ContentAtStake::refusal($this->accessManager, ContentAtStake::count($this->entityTypeManager, $nodeType), 'content items')) !== NULL) {
      return $refusal;
    }

    try {
      $label = $nodeType->label();
      // Deleting the type alone leaves its nodes, of a type that is gone:
      // Drupal's own form refuses that. With force the content goes first,
      // through the entity API, a part a call.
      $deleted = 0;
      if ($contentCount > 0) {
        $content = $this->deleteContentOf($id);
        if (isset($content['error'])) {
          return $content;
        }
        $deleted = $content['deleted'];
        if ($deleted < $contentCount) {
          $remaining = (int) $contentCount - $deleted;
          $this->auditLogger->logSuccess('delete_content_type', 'node_type', $id, [
            'label' => $label,
            'deleted_content' => $deleted,
            'remaining' => $remaining,
          ]);
          return [
            'success' => TRUE,
            'data' => [
              'id' => $id,
              'message' => "Deleted $deleted of the $contentCount content items of '$label' ($id); $remaining are left. The type stays until none are: call again with force.",
              'deleted_content' => $deleted,
            ],
          ];
        }
      }
      // With the Trash module on, deleting a node puts it in the trash:
      // the content is out of sight and can be restored, and its type has
      // to stay for that.
      $trashed = $deleted > 0 ? ContentAtStake::onlyInTrash($this->entityTypeManager, 'node', ['type' => $id], 0) : 0;
      if ($trashed > 0) {
        $this->auditLogger->logSuccess('delete_content_type', 'node_type', $id, [
          'label' => $label,
          'deleted_content' => $deleted,
          'in_trash' => $trashed,
        ]);
        return [
          'success' => TRUE,
          'data' => [
            'id' => $id,
            'message' => "Moved $deleted content items of '$label' ($id) to the trash: this site keeps deleted content there. The type stays while the trash holds $trashed of its items. A person has to empty the trash first; then call again.",
            'deleted_content' => $deleted,
            'trashed_count' => $trashed,
          ],
        ];
      }
      // What Drupal deletes with the type beyond its own fields and
      // displays: a view that lists this type is deleted with it. Drupal's
      // own delete form lists that. Asked before the delete.
      $dependents = ConfigDependents::of($nodeType);
      $nodeType->delete();

      $this->auditLogger->logSuccess('delete_content_type', 'node_type', $id, [
        'label' => $label,
        'force' => $force,
        'deleted_content' => $deleted,
      ] + ConfigDependents::names($dependents));

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'message' => ($deleted > 0 ? "Content type '$label' ($id) deleted, with its $deleted content items." : "Content type '$label' ($id) deleted successfully.") . ConfigDependents::after($dependents),
          'deleted_content' => $deleted,
        ] + ConfigDependents::names($dependents),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_content_type', 'node_type', $id, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to delete content type: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Deletes up to FORCE_BATCH nodes of a type, each one the user may delete.
   *
   * Each node counts against the write limits, and a call takes no more
   * than they allow now: the rest is for the next call. One the user may
   * not delete stops the call before any is deleted.
   *
   * @return array
   *   ['deleted' => int], or a refusal.
   */
  private function deleteContentOf(string $type): array {
    $storage = $this->entityTypeManager->getStorage('node');
    // All of the type, as the count above: the type is going away.
    // As many as the write limits allow now, up to a part: the rest is
    // for the next call (with none allowed, canWrite() below says when).
    $take = min(self::FORCE_BATCH, max(1, $this->accessManager->writeAllowance('delete')));
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('type', $type)->sort('nid')->range(0, $take)->execute();
    $nodes = $storage->loadMultiple($ids);
    foreach ($nodes as $node) {
      if (($denied = EntityAccess::denied($node, 'delete')) !== NULL) {
        $denied['error'] .= " Content of the type '$type' has to go with it. Nothing was deleted.";
        return $denied;
      }
    }
    if (!$this->accessManager->canWrite('delete', count($nodes))) {
      return $this->accessManager->getWriteAccessDenied();
    }
    $storage->delete($nodes);
    return ['deleted' => count($nodes)];
  }

  /**
   * Create the body field for a content type.
   *
   * @param string $bundle
   *   The content type ID.
   */
  protected function createBodyField(string $bundle): void {
    // Check if body field storage exists.
    $fieldStorage = $this->entityTypeManager
      ->getStorage('field_storage_config')
      ->load('node.body');

    if (!$fieldStorage) {
      // Drupal 11.5 moved text_with_summary to the module of that name
      // (12 has no other): a site without it gets a long formatted text.
      $hasSummaryType = $this->fieldTypeManager === NULL || SummaryType::usable($this->fieldTypeManager);
      // Create field storage.
      $fieldStorage = $this->entityTypeManager
        ->getStorage('field_storage_config')
        ->create([
          'field_name' => 'body',
          'entity_type' => 'node',
          'type' => $hasSummaryType ? 'text_with_summary' : 'text_long',
          'cardinality' => 1,
        ]);
      $fieldStorage->save();
    }
    // The storage may be there already, of either type.
    $withSummary = $fieldStorage->getType() === 'text_with_summary';

    // Create field instance.
    $field = $this->entityTypeManager
      ->getStorage('field_config')
      ->create([
        'field_storage' => $fieldStorage,
        'bundle' => $bundle,
        'label' => 'Body',
        'settings' => $withSummary ? ['display_summary' => TRUE] : [],
      ]);
    $field->save();

    // Set form display.
    $formDisplay = $this->entityTypeManager
      ->getStorage('entity_form_display')
      ->load('node.' . $bundle . '.default');

    if (!$formDisplay) {
      $formDisplay = $this->entityTypeManager
        ->getStorage('entity_form_display')
        ->create([
          'targetEntityType' => 'node',
          'bundle' => $bundle,
          'mode' => 'default',
          'status' => TRUE,
        ]);
    }

    $formDisplay->setComponent('body', [
      'type' => $withSummary ? 'text_textarea_with_summary' : 'text_textarea',
      'weight' => 0,
    ])->save();

    // Set view display.
    $viewDisplay = $this->entityTypeManager
      ->getStorage('entity_view_display')
      ->load('node.' . $bundle . '.default');

    if (!$viewDisplay) {
      $viewDisplay = $this->entityTypeManager
        ->getStorage('entity_view_display')
        ->create([
          'targetEntityType' => 'node',
          'bundle' => $bundle,
          'mode' => 'default',
          'status' => TRUE,
        ]);
    }

    $viewDisplay->setComponent('body', [
      'type' => 'text_default',
      'weight' => 0,
      'label' => 'hidden',
    ])->save();
  }

}
