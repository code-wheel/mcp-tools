<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_batch\Service;

use Drupal\node\NodeInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ActiveWorkspace;
use Drupal\mcp_tools\Service\AdminRoles;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\PowerfulRoles;
use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\mcp_tools\Service\EntityReferences;
use Drupal\mcp_tools\Service\FieldValue;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\McpClientBridge;
use Drupal\mcp_tools\Service\OwnRoles;
use Drupal\mcp_tools\Service\TermParent;
use Drupal\mcp_tools\Service\TextFormat;
use Drupal\mcp_tools\Service\TextLoss;

/**
 * Service for batch/bulk operations.
 *
 * Many redirects at once are mcp_redirect_import
 * (RedirectService::importRedirects, mcp_tools_redirect), tested by
 * RedirectDestinationKernelTest::testAnImportWarnsPerRedirect. A copy that
 * lived here had no tool and lacked its destination check; removed in
 * beta25.
 */
class BatchService {

  /**
   * Maximum items per batch operation.
   */
  public const BATCH_LIMIT = 50;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected AccountProxyInterface $currentUser,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected TimeInterface $time,
    protected ?McpClientBridge $clientBridge = NULL,
    protected ?ModerationInformationInterface $moderationInformation = NULL,
    protected ?WhereUsed $whereUsed = NULL,
  ) {}

  /**
   * Why a status cannot be set on this node, or NULL.
   *
   * On moderated content Content Moderation sets the status from the state
   * on save: the status asked for was put back, or refused as a permission
   * with no way on. The content tools say the same.
   */
  private function moderated(object $node): ?string {
    if ($this->moderationInformation === NULL || !$this->moderationInformation->isModeratedEntity($node)) {
      return NULL;
    }
    $what = $node->isNew() ? "Content type '{$node->bundle()}'" : 'Content ' . $node->id();
    return "$what is under a moderation workflow: its state decides whether it is published. Leave status out, and use mcp_moderation_set_state for that.";
  }

  /**
   * Create multiple content items at once.
   *
   * @param string $contentType
   *   The content type machine name.
   * @param array $items
   *   Array of items to create. Each item should have
   *   'title' and optionally 'fields'.
   *
   * @return array
   *   Result with created items and any errors.
   */
  public function createMultipleContent(string $contentType, array $items): array {
    if (!$this->accessManager->canWrite('write', count($items))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($items)) {
      return ['success' => FALSE, 'error' => 'No items provided for batch creation.'];
    }

    if (count($items) > self::BATCH_LIMIT) {
      return [
        'success' => FALSE,
        'error' => sprintf('Batch limit exceeded. Maximum %d items allowed per operation.', self::BATCH_LIMIT),
      ];
    }

    // Validate content type exists.
    $nodeType = $this->entityTypeManager->getStorage('node_type')->load($contentType);
    if ($nodeType && ($denied = EntityAccess::createDenied('node', $contentType)) !== NULL) {
      return $denied;
    }
    if (!$nodeType) {
      return ['success' => FALSE, 'error' => "Content type '$contentType' not found."];
    }

    $fieldDefinitions = $this->entityFieldManager->getFieldDefinitions('node', $contentType);

    $created = [];
    $errors = [];
    $notices = [];

    foreach ($items as $index => $item) {
      $this->clientBridge?->progress($index + 1, count($items), sprintf('Creating item %d of %d', $index + 1, count($items)));
      if (!is_array($item) || !is_array($item['fields'] ?? [])) {
        $errors[] = [
          'index' => $index,
          'error' => "An item is an object with 'title' and, if wanted, 'fields' as an object of field names and values.",
          'data' => $item,
        ];
        continue;
      }
      $title = $item['title'] ?? '';
      if (empty($title)) {
        $errors[] = [
          'index' => $index,
          'error' => 'Title is required.',
          'data' => $item,
        ];
        continue;
      }

      // As in an update: "true" was saved as no, and the call said nothing.
      if (isset($item['status']) && ($item['status'] = FieldValue::yesOrNo($item['status'])) === NULL) {
        $errors[] = [
          'index' => $index,
          'error' => 'status takes true or false: true publishes, false leaves it unpublished.',
          'data' => $item,
        ];
        continue;
      }

      try {
        $nodeData = [
          'type' => $contentType,
          'title' => $title,
          'uid' => $item['uid'] ?? $this->currentUser->id(),
          'status' => $item['status'] ?? 0,
        ];

        // Process fields. A name the type does not have refuses the item.
        $asGiven = [];
        if (!empty($item['fields'])) {
          if (($why = FieldValue::unknown($fieldDefinitions, array_keys($item['fields']), "node $contentType")) !== NULL) {
            throw new \InvalidArgumentException($why);
          }
          foreach ($item['fields'] as $fieldName => $value) {
            $fieldName = (string) FieldValue::fieldName($fieldDefinitions, (string) $fieldName);
            // Create access was asked for the type of the call.
            if ($fieldName === 'type') {
              throw new \InvalidArgumentException("The content type goes in 'content_type', not among the fields.");
            }
            $nodeData[$fieldName] = $this->normalizeFieldValue($fieldName, $value, $fieldDefinitions);
            $asGiven[$fieldName] = $value;
          }
        }

        $node = $this->entityTypeManager->getStorage('node')->create($nodeData);
        // An owner or a status given among the fields is given all the same.
        if ((isset($item['status']) || array_key_exists('status', $asGiven)) && ($why = $this->moderated($node)) !== NULL) {
          throw new \InvalidArgumentException($why);
        }
        // Use getCurrentTime() to avoid frozen REQUEST_TIME in server mode.
        $now = $this->time->getCurrentTime();
        $node->setCreatedTime($now);
        $node->setChangedTime($now);
        // The fields the item set: the owner and the status only when
        // given, the defaults are the tool's.
        $given = array_diff(array_keys($nodeData), ['type', 'uid', 'status']);
        foreach (['status', 'uid'] as $field) {
          if (isset($item[$field]) || array_key_exists($field, $asGiven)) {
            $given[] = $field;
          }
        }
        if (($denied = EntityAccess::fieldsDenied($node, $given)) !== NULL) {
          throw new \InvalidArgumentException($denied['error']);
        }
        if (($problem = EntityReferences::problem($node)) !== NULL) {
          throw new \InvalidArgumentException($problem);
        }
        $node->save();
        // A node always is; the unit tests' stand-in is not.
        if ($node instanceof FieldableEntityInterface && ($notice = TextLoss::notice($node, $asGiven)) !== '') {
          $notices[$notice][] = $index;
        }

        $created[] = [
          'index' => $index,
          'nid' => $node->id(),
          'uuid' => $node->uuid(),
          'title' => $title,
          'url' => $node->toUrl()->toString(),
        ];
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'error' => $e->getMessage(),
          'data' => $item,
        ];
      }
    }

    $this->auditLogger->logSuccess('batch_create_content', 'node', 'bulk', [
      'content_type' => $contentType,
      'total_requested' => count($items),
      'created' => count($created),
      'errors' => count($errors),
    ]);

    return $this->batchResult([
      'content_type' => $contentType,
      'total_requested' => count($items),
      'created_count' => count($created),
      'error_count' => count($errors),
      'created' => $created,
      'errors' => $errors,
      'message' => sprintf('Batch create complete: %d created, %d errors.', count($created), count($errors)) . self::itemNotices($notices),
    ]);
  }

  /**
   * Update multiple content items at once.
   *
   * @param array $updates
   *   Array of updates. Each should have 'id' (nid) and 'fields' to update.
   *
   * @return array
   *   Result with updated items and any errors.
   */
  public function updateMultipleContent(array $updates): array {
    if (!$this->accessManager->canWrite('write', count($updates))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($updates)) {
      return ['success' => FALSE, 'error' => 'No updates provided.'];
    }

    if (count($updates) > self::BATCH_LIMIT) {
      return [
        'success' => FALSE,
        'error' => sprintf('Batch limit exceeded. Maximum %d items allowed per operation.', self::BATCH_LIMIT),
      ];
    }

    $updated = [];
    $errors = [];
    $notices = [];
    $waiting = 0;

    foreach ($updates as $index => $update) {
      $this->clientBridge?->progress($index + 1, count($updates), sprintf('Updating item %d of %d', $index + 1, count($updates)));
      if (!is_array($update) || !is_array($update['fields'] ?? []) || !is_scalar($update['id'] ?? $update['nid'] ?? 0)) {
        $errors[] = [
          'index' => $index,
          'error' => "An update is an object with 'id' (a node ID) and 'fields' as an object of field names and values.",
          'data' => $update,
        ];
        continue;
      }
      $nid = $update['id'] ?? $update['nid'] ?? NULL;
      if (empty($nid)) {
        $errors[] = [
          'index' => $index,
          'error' => 'Node ID (id or nid) is required.',
          'data' => $update,
        ];
        continue;
      }

      $fields = $update['fields'] ?? [];
      if (empty($fields)) {
        $errors[] = [
          'index' => $index,
          'error' => 'At least one field to update is required.',
          'data' => $update,
        ];
        continue;
      }

      try {
        // The newest version, as the single update takes it: on moderated
        // content with a draft that waits, what is live was edited, so the
        // change was public at once and the draft left behind.
        $node = LatestRevision::forEdit($this->entityTypeManager, 'node', (int) $nid);
        if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
          $errors[] = ['index' => $index, 'data' => $update, 'error' => $denied['error']];
          continue;
        }
        if (!$node) {
          $errors[] = [
            'index' => $index,
            'error' => "Node with ID $nid not found.",
            'data' => $update,
          ];
          continue;
        }

        $fieldDefinitions = $this->entityFieldManager->getFieldDefinitions('node', $node->bundle());

        // A name the type does not have was skipped, and the update said
        // success.
        if (($why = FieldValue::unknown($fieldDefinitions, array_keys($fields), "node $nid ({$node->bundle()})")) !== NULL) {
          $errors[] = ['index' => $index, 'data' => $update, 'error' => $why];
          continue;
        }
        if (array_key_exists('status', $fields) && ($why = $this->moderated($node)) !== NULL) {
          $errors[] = ['index' => $index, 'data' => $update, 'error' => $why];
          continue;
        }
        if (array_key_exists('status', $fields)) {
          $fields['status'] = FieldValue::yesOrNo($fields['status']);
          if ($fields['status'] === NULL) {
            $errors[] = [
              'index' => $index,
              'error' => 'status takes true or false: true publishes, false unpublishes.',
              'data' => $update,
            ];
            continue;
          }
        }
        $given = [];
        foreach (array_keys($fields) as $fieldName) {
          $given[] = (string) FieldValue::fieldName($fieldDefinitions, (string) $fieldName);
        }
        if (($denied = EntityAccess::fieldsDenied($node, $given)) !== NULL) {
          $errors[] = ['index' => $index, 'data' => $update, 'error' => $denied['error']];
          continue;
        }

        $asGiven = [];
        foreach ($fields as $fieldName => $value) {
          if ($fieldName === 'title') {
            $node->setTitle($value);
            continue;
          }
          if ($fieldName === 'status') {
            $value ? $node->setPublished() : $node->setUnpublished();
            continue;
          }

          $fieldName = (string) FieldValue::fieldName($fieldDefinitions, (string) $fieldName);
          $node->set($fieldName, $this->normalizeFieldValue($fieldName, $value, $fieldDefinitions));
          $asGiven[$fieldName] = $value;
        }

        $node->setNewRevision(TRUE);
        $node->setRevisionLogMessage('Batch updated via MCP Tools');
        if (($problem = EntityReferences::problem($node)) !== NULL) {
          throw new \InvalidArgumentException($problem);
        }
        $node->save();
        // A node always is; the unit tests' stand-in is not.
        if ($node instanceof FieldableEntityInterface && ($notice = TextLoss::notice($node, $asGiven)) !== '') {
          $notices[$notice][] = $index;
        }

        $waits = $this->moderationInformation !== NULL && $this->moderationInformation->isModeratedEntity($node)
          && !$node->isDefaultRevision() && ActiveWorkspace::get() === NULL;
        $waiting += $waits ? 1 : 0;
        $updated[] = [
          'index' => $index,
          'nid' => (int) $nid,
          'title' => $node->getTitle(),
          'revision_id' => $node->getRevisionId(),
        ] + ($waits ? ['draft' => TRUE] : []);
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'error' => $e->getMessage(),
          'data' => $update,
        ];
      }
    }

    $this->auditLogger->logSuccess('batch_update_content', 'node', 'bulk', [
      'total_requested' => count($updates),
      'updated' => count($updated),
      'errors' => count($errors),
    ]);

    return $this->batchResult([
      'total_requested' => count($updates),
      'updated_count' => count($updated),
      'error_count' => count($errors),
      'updated' => $updated,
      'errors' => $errors,
      'message' => sprintf('Batch update complete: %d updated, %d errors.', count($updated), count($errors))
        . ($waiting > 0 ? sprintf(' %d of them (marked draft) went to a draft that waits, not to what is live: publish each with mcp_moderation_set_state.', $waiting) : '')
        . self::itemNotices($notices),
    ]);
  }

  /**
   * Delete multiple content items at once.
   *
   * @param array $ids
   *   Array of node IDs to delete.
   * @param bool $force
   *   If TRUE, delete even published content. Default FALSE.
   *
   * @return array
   *   Result with deleted items and any errors.
   */
  public function deleteMultipleContent(array $ids, bool $force = FALSE): array {
    if (!$this->accessManager->canWrite('delete', count($ids))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($ids)) {
      return ['success' => FALSE, 'error' => 'No node IDs provided for deletion.'];
    }

    if (count($ids) > self::BATCH_LIMIT) {
      return [
        'success' => FALSE,
        'error' => sprintf('Batch limit exceeded. Maximum %d items allowed per operation.', self::BATCH_LIMIT),
      ];
    }

    $deleted = [];
    $skipped = [];
    $errors = [];
    // Asked once for all of them, before any is deleted: what points at
    // each page. Reference fields of what is live only: a search of every
    // text for every page of a batch would cost fifty deletes' worth.
    $pointedAt = $this->whereUsed?->countsOf('node', $ids) ?? [];

    foreach ($ids as $index => $nid) {
      $this->clientBridge?->progress($index + 1, count($ids), sprintf('Processing node %d of %d', $index + 1, count($ids)));
      try {
        $node = $this->entityTypeManager->getStorage('node')->load($nid);
        if ($node && ($denied = EntityAccess::denied($node, 'delete')) !== NULL) {
          $errors[] = ['index' => $index, 'nid' => $nid, 'error' => $denied['error']];
          continue;
        }
        if (!$node) {
          $errors[] = [
            'index' => $index,
            'nid' => $nid,
            'error' => 'Node not found.',
          ];
          continue;
        }

        // Safety check: don't delete published content unless forced.
        if (!$force && self::isPublishedInAnyLanguage($node)) {
          $skipped[] = [
            'index' => $index,
            'nid' => (int) $nid,
            'title' => $node->getTitle(),
            'reason' => 'Node is published. Use force=true to delete published content.',
          ];
          continue;
        }

        $title = $node->getTitle();
        $type = $node->bundle();
        $node->delete();

        $deleted[] = [
          'index' => $index,
          'nid' => (int) $nid,
          'title' => $title,
          'type' => $type,
          'used_by_count' => (int) ($pointedAt[$nid] ?? 0),
        ];
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'nid' => $nid,
          'error' => $e->getMessage(),
        ];
      }
    }

    $this->auditLogger->logSuccess('batch_delete_content', 'node', 'bulk', [
      'total_requested' => count($ids),
      'deleted' => count($deleted),
      'skipped' => count($skipped),
      'errors' => count($errors),
      'force' => $force,
    ]);

    return $this->batchResult([
      'total_requested' => count($ids),
      'deleted_count' => count($deleted),
      'skipped_count' => count($skipped),
      'error_count' => count($errors),
      'deleted' => $deleted,
      'skipped' => $skipped,
      'errors' => $errors,
      'message' => sprintf(
        'Batch delete complete: %d deleted, %d skipped, %d errors.',
        count($deleted),
        count($skipped),
        count($errors)
      ) . self::pointedAtWords($deleted),
    ]);
  }

  /**
   * A sentence on the deleted pages that other content pointed at.
   *
   * @param list<array<string, mixed>> $deleted
   *   The deleted pages, each with used_by_count.
   */
  private static function pointedAtWords(array $deleted): string {
    if ($deleted === []) {
      return '';
    }
    $pointedAt = count(array_filter($deleted, static fn(array $item): bool => ($item['used_by_count'] ?? 0) > 0));
    // Said also where the count is none: "0" is of reference fields only.
    $asked = ' Only reference fields were asked: links in text are not looked for in a batch.';
    return $pointedAt === 0
      ? ' No reference field of other content pointed at a deleted page.' . $asked
      : sprintf(' %d of the deleted pages %s pointed at by other content, which now shows nothing in its place: see used_by_count of each.', $pointedAt, $pointedAt === 1 ? 'was' : 'were') . $asked;
  }

  /**
   * Publish or unpublish multiple content items.
   *
   * @param array $ids
   *   Array of node IDs.
   * @param bool $publish
   *   TRUE to publish, FALSE to unpublish.
   * @param string|null $langcode
   *   The language version to change in each; NULL for the source.
   *
   * @return array
   *   Result with processed items and any errors.
   */
  public function publishMultiple(array $ids, bool $publish = TRUE, ?string $langcode = NULL): array {
    if (!$this->accessManager->canWrite('write', count($ids))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($ids)) {
      return ['success' => FALSE, 'error' => 'No node IDs provided.'];
    }

    if (count($ids) > self::BATCH_LIMIT) {
      return [
        'success' => FALSE,
        'error' => sprintf('Batch limit exceeded. Maximum %d items allowed per operation.', self::BATCH_LIMIT),
      ];
    }

    $processed = [];
    $unchanged = [];
    $errors = [];
    $action = $publish ? 'published' : 'unpublished';

    foreach ($ids as $index => $nid) {
      try {
        $node = $this->entityTypeManager->getStorage('node')->load($nid);
        if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
          $errors[] = ['index' => $index, 'nid' => $nid, 'error' => $denied['error']];
          continue;
        }
        if (!$node) {
          $errors[] = [
            'index' => $index,
            'nid' => $nid,
            'error' => 'Node not found.',
          ];
          continue;
        }

        // Each language version is published on its own: with a language,
        // that version of each item is changed, as single publish does.
        if ($langcode !== NULL && $langcode !== '') {
          if (!$node->hasTranslation($langcode)) {
            $errors[] = [
              'index' => $index,
              'nid' => $nid,
              'error' => sprintf("No '%s' version. Its language versions: %s.", $langcode, implode(', ', array_keys($node->getTranslationLanguages()))),
            ];
            continue;
          }
          $node = $node->getTranslation($langcode);
          // Node grants are per language: the version changed is checked.
          if (($denied = EntityAccess::denied($node, 'update')) !== NULL) {
            $errors[] = ['index' => $index, 'nid' => $nid, 'error' => $denied['error']];
            continue;
          }
        }

        // Check if already in desired state.
        if ($publish === $node->isPublished()) {
          $unchanged[] = [
            'index' => $index,
            'nid' => (int) $nid,
            'title' => $node->getTitle(),
            'status' => $action,
          ];
          continue;
        }

        if (($why = $this->moderated($node)) !== NULL) {
          $errors[] = ['index' => $index, 'nid' => $nid, 'error' => $why];
          continue;
        }
        if (($denied = EntityAccess::fieldsDenied($node, ['status'])) !== NULL) {
          $errors[] = ['index' => $index, 'nid' => $nid, 'error' => $denied['error']];
          continue;
        }
        $publish ? $node->setPublished() : $node->setUnpublished();
        $node->setNewRevision(TRUE);
        $node->setRevisionLogMessage(ucfirst($action) . ' via MCP Tools batch operation');
        $node->save();

        $processed[] = [
          'index' => $index,
          'nid' => (int) $nid,
          'title' => $node->getTitle(),
          'status' => $action,
        ];
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'nid' => $nid,
          'error' => $e->getMessage(),
        ];
      }
    }

    $this->auditLogger->logSuccess('batch_publish_content', 'node', 'bulk', [
      'action' => $action,
      'total_requested' => count($ids),
      'processed' => count($processed),
      'unchanged' => count($unchanged),
      'errors' => count($errors),
    ]);

    return $this->batchResult([
      'action' => $action,
      'total_requested' => count($ids),
      'processed_count' => count($processed),
      'unchanged_count' => count($unchanged),
      'error_count' => count($errors),
      'processed' => $processed,
      'unchanged' => $unchanged,
      'errors' => $errors,
      'message' => sprintf(
        'Batch %s complete: %d %s, %d unchanged, %d errors.',
        $publish ? 'publish' : 'unpublish',
        count($processed),
        $action,
        count($unchanged),
        count($errors)
      ),
    ]);
  }

  /**
   * Why a person is asked before these accounts get this role, or NULL.
   *
   * @param string $role
   *   The role machine name.
   * @param array $userIds
   *   Array of user IDs.
   */
  public function whyAskForRole(string $role, array $userIds): ?string {
    if (AdminRoles::isAdmin($this->entityTypeManager, $role) || count($userIds) > self::BATCH_LIMIT) {
      return NULL;
    }
    $names = [];
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple(array_filter($userIds, 'is_numeric')) as $uid => $user) {
      // Not those the call refuses, nor those that have the role.
      if ((int) $uid === 1 || $user->hasRole($role) || OwnRoles::raising($this->entityTypeManager, $this->currentUser, (int) $uid, [$role]) !== []
        || EntityAccess::denied($user, 'update') !== NULL || EntityAccess::fieldsDenied($user, ['roles']) !== NULL) {
        continue;
      }
      $names[] = PowerfulRoles::quoted($user->getAccountName());
    }
    if ($names === []) {
      return NULL;
    }
    $who = count($names) === 1 ? sprintf('The account %s', $names[0])
      : sprintf('%d accounts (%s%s)', count($names), implode(', ', array_slice($names, 0, 10)), count($names) > 10 ? ', and more' : '');
    return PowerfulRoles::question($this->entityTypeManager, [$role], $who);
  }

  /**
   * Assign a role to multiple users.
   *
   * @param string $role
   *   The role machine name to assign.
   * @param array $userIds
   *   Array of user IDs.
   *
   * @return array
   *   Result with processed users and any errors.
   */
  public function assignRoleToUsers(string $role, array $userIds): array {
    if (!$this->accessManager->canWrite('write', count($userIds))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($role)) {
      return ['success' => FALSE, 'error' => 'Role is required.'];
    }

    // Block assigning an administrator role: by its flag, and by its name
    // as the user tools do. This used to refuse the name "administrator"
    // and nothing else.
    if (AdminRoles::isAdmin($this->entityTypeManager, $role)) {
      return [
        'success' => FALSE,
        'error' => "The role '$role' is an administrator role. It cannot be assigned via MCP batch operations.",
      ];
    }

    if (empty($userIds)) {
      return ['success' => FALSE, 'error' => 'No user IDs provided.'];
    }

    if (count($userIds) > self::BATCH_LIMIT) {
      return [
        'success' => FALSE,
        'error' => sprintf('Batch limit exceeded. Maximum %d items allowed per operation.', self::BATCH_LIMIT),
      ];
    }

    // Verify role exists.
    $roleEntity = $this->entityTypeManager->getStorage('user_role')->load($role);
    if (!$roleEntity) {
      return [
        'success' => FALSE,
        'error' => "Role '$role' not found."
          . " Use mcp_structure_list_roles to see available roles.",
      ];
    }

    $assigned = [];
    $already_has = [];
    $errors = [];

    foreach ($userIds as $index => $uid) {
      // Skip uid 1 (super admin).
      if ((int) $uid === 1) {
        $errors[] = [
          'index' => $index,
          'uid' => $uid,
          'error' => 'Cannot modify the super admin user (uid 1).',
        ];
        continue;
      }

      // Not a role above the connection.
      if (OwnRoles::raising($this->entityTypeManager, $this->currentUser, (int) $uid, [$role]) !== []) {
        $errors[] = [
          'index' => $index,
          'uid' => $uid,
          'error' => ucfirst(OwnRoles::why($this->currentUser, (int) $uid)) . '. A person can assign this role.',
        ];
        continue;
      }

      try {
        $user = $this->entityTypeManager->getStorage('user')->load($uid);
        // And the roles field, which core keeps for "administer users".
        if ($user && ($denied = EntityAccess::denied($user, 'update') ?? EntityAccess::fieldsDenied($user, ['roles'])) !== NULL) {
          $errors[] = ['index' => $index, 'uid' => $uid, 'error' => $denied['error']];
          continue;
        }
        if (!$user) {
          $errors[] = [
            'index' => $index,
            'uid' => $uid,
            'error' => 'User not found.',
          ];
          continue;
        }

        // Check if user already has the role.
        if ($user->hasRole($role)) {
          $already_has[] = [
            'index' => $index,
            'uid' => (int) $uid,
            'username' => $user->getAccountName(),
          ];
          continue;
        }

        $user->addRole($role);
        $user->save();

        $assigned[] = [
          'index' => $index,
          'uid' => (int) $uid,
          'username' => $user->getAccountName(),
        ];
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'uid' => $uid,
          'error' => $e->getMessage(),
        ];
      }
    }

    $this->auditLogger->logSuccess('batch_assign_role', 'user', 'bulk', [
      'role' => $role,
      'total_requested' => count($userIds),
      'assigned' => count($assigned),
      'already_had' => count($already_has),
      'errors' => count($errors),
    ]);

    return $this->batchResult([
      'role' => $role,
      'total_requested' => count($userIds),
      'assigned_count' => count($assigned),
      'already_had_count' => count($already_has),
      'error_count' => count($errors),
      'assigned' => $assigned,
      'already_had' => $already_has,
      'errors' => $errors,
      'message' => sprintf(
        "Batch role assignment complete: %d assigned '%s', %d already had role, %d errors.",
        count($assigned),
        $role,
        count($already_has),
        count($errors)
      ),
    ]);
  }

  /**
   * Create multiple taxonomy terms at once.
   *
   * @param string $vocabulary
   *   The vocabulary machine name.
   * @param array $terms
   *   Array of terms to create. Each can be a string (term name) or
   *   array with 'name', 'description', 'parent', 'weight'.
   *
   * @return array
   *   Result with created terms and any errors.
   */
  public function createMultipleTerms(string $vocabulary, array $terms): array {
    if (!$this->accessManager->canWrite('write', count($terms))) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (empty($vocabulary)) {
      return ['success' => FALSE, 'error' => 'Vocabulary is required.'];
    }

    if (empty($terms)) {
      return ['success' => FALSE, 'error' => 'No terms provided for batch creation.'];
    }

    if (count($terms) > self::BATCH_LIMIT) {
      return [
        'success' => FALSE,
        'error' => sprintf('Batch limit exceeded. Maximum %d items allowed per operation.', self::BATCH_LIMIT),
      ];
    }

    // Verify vocabulary exists.
    $vocab = $this->entityTypeManager->getStorage('taxonomy_vocabulary')->load($vocabulary);
    if (!$vocab) {
      return [
        'success' => FALSE,
        'error' => "Vocabulary '$vocabulary' not found."
          . " Use mcp_structure_list_vocabularies to see available vocabularies.",
      ];
    }
    // Drupal's access, as on the site (EntityAccess): "create terms in"
    // the vocabulary, as the structure tool asks.
    if (($denied = EntityAccess::createDenied('taxonomy_term', $vocabulary)) !== NULL) {
      return $denied;
    }

    $created = [];
    $skipped = [];
    $errors = [];
    // A parent may be a term made earlier in this call, by its name.
    $madeNow = [];

    foreach ($terms as $index => $termData) {
      // Normalize to array format.
      if (is_string($termData)) {
        $termData = ['name' => $termData];
      }

      if (!is_array($termData) || !is_scalar($termData['name'] ?? '')) {
        $errors[] = [
          'index' => $index,
          'error' => "A term is its name as text, or an object with 'name' as text.",
          'data' => $termData,
        ];
        continue;
      }
      $name = (string) ($termData['name'] ?? '');
      if (empty($name)) {
        $errors[] = [
          'index' => $index,
          'error' => 'Term name is required.',
          'data' => $termData,
        ];
        continue;
      }

      // Check for existing term with same name.
      // SECURITY NOTE: accessCheck(FALSE) is intentional here.
      // This is a system-level duplicate check - we need to prevent
      // duplicates regardless of the current user's access permissions.
      $existing = $this->entityTypeManager->getStorage('taxonomy_term')
        ->getQuery()
        ->accessCheck(FALSE)
        ->condition('vid', $vocabulary)
        ->condition('name', $name)
        ->execute();

      if (!empty($existing)) {
        $skipped[] = [
          'index' => $index,
          'name' => $name,
          'reason' => 'Term already exists.',
          'existing_tid' => reset($existing),
        ];
        continue;
      }

      try {
        $termValues = [
          'vid' => $vocabulary,
          'name' => $name,
          'description' => [
            'value' => $termData['description'] ?? '',
            'format' => TextFormat::resolve($this->entityTypeManager),
          ],
          'weight' => $termData['weight'] ?? 0,
        ];

        if (isset($termData['parent'])) {
          $parent = TermParent::resolve($this->entityTypeManager, $vocabulary, $termData['parent'], $madeNow);
          if (is_string($parent)) {
            $errors[] = ['index' => $index, 'error' => $parent, 'data' => $termData];
            continue;
          }
          if ($parent > 0) {
            $termValues['parent'] = ['target_id' => $parent];
          }
        }

        $term = $this->entityTypeManager->getStorage('taxonomy_term')->create($termValues);
        $term->save();
        $madeNow[$name] = (int) $term->id();

        $created[] = [
          'index' => $index,
          'tid' => $term->id(),
          'name' => $name,
        ];
      }
      catch (\Throwable $e) {
        $errors[] = [
          'index' => $index,
          'error' => $e->getMessage(),
          'data' => $termData,
        ];
      }
    }

    $this->auditLogger->logSuccess('batch_create_terms', 'taxonomy_term', 'bulk', [
      'vocabulary' => $vocabulary,
      'total_requested' => count($terms),
      'created' => count($created),
      'skipped' => count($skipped),
      'errors' => count($errors),
    ]);

    return $this->batchResult([
      'vocabulary' => $vocabulary,
      'total_requested' => count($terms),
      'created_count' => count($created),
      'skipped_count' => count($skipped),
      'error_count' => count($errors),
      'created' => $created,
      'skipped' => $skipped,
      'errors' => $errors,
      'message' => sprintf(
        'Batch term creation complete: %d created, %d skipped, %d errors.',
        count($created),
        count($skipped),
        count($errors)
      ),
    ]);
  }

  /**
   * Normalize field value based on field type.
   *
   * @param string $fieldName
   *   The field name.
   * @param mixed $value
   *   The field value.
   * @param array $fieldDefinitions
   *   The field definitions.
   *
   * @return mixed
   *   The normalized value.
   */
  protected function normalizeFieldValue(string $fieldName, mixed $value, array $fieldDefinitions): mixed {
    if (!isset($fieldDefinitions[$fieldName])) {
      return $value;
    }
    return FieldValue::normalize($this->entityTypeManager, $fieldDefinitions[$fieldName], $value, $this->entityFieldManager);
  }

  /**
   * What the text formats do not let through, by item, for the message.
   *
   * @param array<string, int[]> $notices
   *   The items, by what TextLoss said of them.
   */
  private static function itemNotices(array $notices): string {
    $said = '';
    foreach ($notices as $notice => $indexes) {
      $said .= ' ' . (count($indexes) === 1 ? 'Item ' : 'Items ') . implode(', ', $indexes) . ': ' . $notice;
    }
    return $said;
  }

  /**
   * Whether any language version of a page is published.
   *
   * A delete takes them all: a draft with a published translation was
   * deleted as an unpublished page.
   */
  public static function isPublishedInAnyLanguage(NodeInterface $node): bool {
    if ($node->isPublished()) {
      return TRUE;
    }
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      if ($node->getTranslation($langcode)->isPublished()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Reports a batch in which every item failed as a failure.
   *
   * A batch used to answer "success" whatever happened, with the errors
   * listed inside. When every item has an error, nothing was done and the
   * call did not succeed. A batch in which some items worked stays a
   * success, with its errors listed.
   *
   * @param array $data
   *   The batch result: total_requested, error_count, errors and the rest.
   *
   * @return array
   *   The tool result.
   */
  private function batchResult(array $data): array {
    $total = (int) ($data['total_requested'] ?? 0);
    $failed = (int) ($data['error_count'] ?? 0);
    if ($failed > 0 && $failed >= $total) {
      $first = $data['errors'][0]['error'] ?? 'unknown error';
      return [
        'success' => FALSE,
        'error' => sprintf('None of the %d items could be processed. First error: %s', $total, $first),
      ];
    }
    return ['success' => TRUE, 'data' => $data];
  }

}
