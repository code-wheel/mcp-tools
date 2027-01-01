<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_moderation\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\content_moderation\ModerationInformationInterface;
use Drupal\content_moderation\StateTransitionValidationInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;

/**
 * Service for content moderation operations.
 */
class ModerationService {

  /**
   * How many ids go into one query of content by state.
   */
  public const ID_CHUNK = 500;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ModerationInformationInterface $moderationInformation,
    protected StateTransitionValidationInterface $stateTransitionValidation,
    protected AccountProxyInterface $currentUser,
    protected TimeInterface $time,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
  ) {}

  /**
   * List all workflows with their states and transitions.
   *
   * @return array
   *   Workflows data.
   */
  public function listWorkflows(): array {
    $workflowStorage = $this->entityTypeManager->getStorage('workflow');
    $workflows = $workflowStorage->loadMultiple();

    $result = [];
    foreach ($workflows as $workflow) {
      // Only include content moderation workflows.
      if ($workflow->getTypePlugin()->getPluginId() !== 'content_moderation') {
        continue;
      }

      $typePlugin = $workflow->getTypePlugin();
      $states = [];
      foreach ($typePlugin->getStates() as $stateId => $state) {
        $states[$stateId] = [
          'id' => $stateId,
          'label' => $state->label(),
          'published' => $state->isPublishedState(),
          'default_revision' => $state->isDefaultRevisionState(),
        ];
      }

      $transitions = [];
      foreach ($typePlugin->getTransitions() as $transitionId => $transition) {
        $fromStates = [];
        foreach ($transition->from() as $fromState) {
          $fromStates[] = $fromState->id();
        }
        $transitions[$transitionId] = [
          'id' => $transitionId,
          'label' => $transition->label(),
          'from' => $fromStates,
          'to' => $transition->to()->id(),
        ];
      }

      // Get entity types using this workflow.
      $entityTypes = $typePlugin->getEntityTypes();

      $result[] = [
        'id' => $workflow->id(),
        'label' => $workflow->label(),
        'states' => $states,
        'transitions' => $transitions,
        'entity_types' => $entityTypes,
      ];
    }

    return [
      'success' => TRUE,
      'data' => [
        'total' => count($result),
        'workflows' => $result,
      ],
    ];
  }

  /**
   * Get details of a specific workflow.
   *
   * @param string $id
   *   The workflow ID.
   *
   * @return array
   *   Workflow details.
   */
  public function getWorkflow(string $id): array {
    $workflow = $this->entityTypeManager->getStorage('workflow')->load($id);

    if (!$workflow) {
      return ['success' => FALSE, 'error' => "Workflow '$id' not found."];
    }

    $typePlugin = $workflow->getTypePlugin();

    if ($typePlugin->getPluginId() !== 'content_moderation') {
      return ['success' => FALSE, 'error' => "Workflow '$id' is not a content moderation workflow."];
    }

    $states = [];
    foreach ($typePlugin->getStates() as $stateId => $state) {
      $states[$stateId] = [
        'id' => $stateId,
        'label' => $state->label(),
        'published' => $state->isPublishedState(),
        'default_revision' => $state->isDefaultRevisionState(),
        'weight' => $state->weight(),
      ];
    }

    $transitions = [];
    foreach ($typePlugin->getTransitions() as $transitionId => $transition) {
      $fromStates = [];
      foreach ($transition->from() as $fromState) {
        $fromStates[] = $fromState->id();
      }
      $transitions[$transitionId] = [
        'id' => $transitionId,
        'label' => $transition->label(),
        'from' => $fromStates,
        'to' => $transition->to()->id(),
        'weight' => $transition->weight(),
      ];
    }

    // Get entity type bundles configuration.
    $entityTypeBundles = [];
    foreach ($typePlugin->getEntityTypes() as $entityTypeId) {
      $bundles = $typePlugin->getBundlesForEntityType($entityTypeId);
      $entityTypeBundles[$entityTypeId] = $bundles;
    }

    return [
      'success' => TRUE,
      'data' => [
        'id' => $workflow->id(),
        'label' => $workflow->label(),
        'states' => $states,
        'transitions' => $transitions,
        'entity_types' => $entityTypeBundles,
      ],
    ];
  }

  /**
   * Get current moderation state of an entity.
   *
   * @param string $entityType
   *   The entity type ID (e.g., 'node').
   * @param int $entityId
   *   The entity ID.
   *
   * @return array
   *   Moderation state data.
   */
  public function getModerationState(string $entityType, int $entityId): array {
    $entity = LatestRevision::load($this->entityTypeManager, $entityType, $entityId);
    if ($entity && ($denied = EntityAccess::denied($entity, 'view')) !== NULL) {
      return $denied;
    }

    if (!$entity) {
      return ['success' => FALSE, 'error' => "Entity of type '$entityType' with ID $entityId not found."];
    }

    // Check if entity is moderated.
    if (!$this->moderationInformation->isModeratedEntity($entity)) {
      return ['success' => FALSE, 'error' => "Entity is not under content moderation."];
    }

    // Get the workflow for this entity.
    $workflow = $this->moderationInformation->getWorkflowForEntity($entity);

    if (!$workflow) {
      return ['success' => FALSE, 'error' => "No workflow found for this entity."];
    }

    $currentState = $entity->get('moderation_state')->value;
    $typePlugin = $workflow->getTypePlugin();
    $state = $typePlugin->getState($currentState);

    // Get available transitions.
    $availableTransitions = [];
    $validTransitions = $this->stateTransitionValidation->getValidTransitions($entity, $this->currentUser);
    foreach ($validTransitions as $transition) {
      $availableTransitions[] = [
        'id' => $transition->id(),
        'label' => $transition->label(),
        'to_state' => $transition->to()->id(),
        'to_state_label' => $transition->to()->label(),
      ];
    }

    // Get entity label/title.
    $label = $entity->label();

    return [
      'success' => TRUE,
      'data' => [
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'label' => $label,
        'workflow_id' => $workflow->id(),
        'current_state' => [
          'id' => $currentState,
          'label' => $state->label(),
          'published' => $state->isPublishedState(),
          'default_revision' => $state->isDefaultRevisionState(),
        ],
        'available_transitions' => $availableTransitions,
      ],
    ];
  }

  /**
   * Set moderation state of an entity (creates a new revision).
   *
   * @param string $entityType
   *   The entity type ID.
   * @param int $entityId
   *   The entity ID.
   * @param string $state
   *   The new moderation state.
   * @param string $revisionMessage
   *   Optional revision log message.
   * @param string|null $langcode
   *   The translation to move; NULL for the version loaded (the source).
   *
   * @return array
   *   Result of the operation.
   */
  public function setModerationState(string $entityType, int $entityId, string $state, string $revisionMessage = '', ?string $langcode = NULL): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // The version of the one language: another language's draft is not
    // moved with it, nor lost under it.
    // The state is this call's to set: it is read as it is, not as an edit
    // would make it (a draft where the user may not keep it).
    $entity = LatestRevision::forEdit($this->entityTypeManager, $entityType, $entityId, $langcode !== NULL && $langcode !== '' ? $langcode : NULL, FALSE);
    if ($entity && ($denied = EntityAccess::denied($entity, 'update')) !== NULL) {
      return $denied;
    }

    if (!$entity) {
      return ['success' => FALSE, 'error' => "Entity of type '$entityType' with ID $entityId not found."];
    }

    // Moderation is per language: a translation waits or is live on its
    // own. Without language, the version loaded (the source).
    if ($langcode !== NULL && $langcode !== '') {
      if (!$entity instanceof TranslatableInterface || !$entity->hasTranslation($langcode)) {
        $have = $entity instanceof TranslatableInterface ? implode(', ', array_keys($entity->getTranslationLanguages())) : $entity->language()->getId();
        return ['success' => FALSE, 'error' => "This $entityType has no '$langcode' version. Its languages: $have."];
      }
      $entity = $entity->getTranslation($langcode);
    }

    // Check if entity is moderated.
    if (!$this->moderationInformation->isModeratedEntity($entity)) {
      return ['success' => FALSE, 'error' => "Entity is not under content moderation."];
    }

    // Get the workflow for this entity.
    $workflow = $this->moderationInformation->getWorkflowForEntity($entity);

    if (!$workflow) {
      return ['success' => FALSE, 'error' => "No workflow found for this entity."];
    }

    $typePlugin = $workflow->getTypePlugin();

    // Validate the target state exists.
    if (!$typePlugin->hasState($state)) {
      $availableStates = array_keys($typePlugin->getStates());
      return [
        'success' => FALSE,
        'error' => "State '$state' does not exist in workflow. Available states: " . implode(', ', $availableStates),
      ];
    }

    $currentState = $entity->get('moderation_state')->value;

    // Check if the transition is valid.
    $validTransitions = $this->stateTransitionValidation->getValidTransitions($entity, $this->currentUser);
    $isValidTransition = FALSE;
    foreach ($validTransitions as $transition) {
      if ($transition->to()->id() === $state) {
        $isValidTransition = TRUE;
        break;
      }
    }

    if (!$isValidTransition && $currentState !== $state) {
      $availableTargets = [];
      foreach ($validTransitions as $transition) {
        $availableTargets[] = $transition->to()->id();
      }
      return [
        'success' => FALSE,
        'error' => "Transition from '$currentState' to '$state' is not allowed. Available transitions: " . implode(', ', $availableTargets),
      ];
    }

    // Already in the requested state.
    if ($currentState === $state) {
      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'entity_id' => $entityId,
          'label' => $entity->label(),
          'previous_state' => $currentState,
          'new_state' => $state,
          'changed' => FALSE,
          'message' => "Entity is already in state '$state'.",
        ],
      ];
    }

    try {
      $previousState = $currentState;

      // Create a new revision.
      $entity->set('moderation_state', $state);

      if ($entity instanceof RevisionLogInterface) {
        $entity->setNewRevision(TRUE);
        $message = $revisionMessage ?: "Moderation state changed from '$previousState' to '$state' via MCP Tools";
        $entity->setRevisionLogMessage($message);
        // Use getCurrentTime() to avoid frozen REQUEST_TIME in server mode.
        $entity->setRevisionCreationTime($this->time->getCurrentTime());
        $entity->setRevisionUserId($this->currentUser->id());
      }

      $entity->save();

      $newState = $typePlugin->getState($state);

      $this->auditLogger->logSuccess('set_moderation_state', $entityType, (string) $entityId, [
        'previous_state' => $previousState,
        'new_state' => $state,
        'workflow' => $workflow->id(),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'entity_id' => $entityId,
          'label' => $entity->label(),
          'previous_state' => $previousState,
          'new_state' => $state,
          'is_published' => $newState->isPublishedState(),
          'changed' => TRUE,
          'language' => $entity->language()->getId(),
          'message' => "Moderation state changed from '$previousState' to '$state' (" . $entity->language()->getId() . ').',
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('set_moderation_state', $entityType, (string) $entityId, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to set moderation state: ' . $e->getMessage()];
    }
  }

  /**
   * Get revision history with moderation states.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param int $entityId
   *   The entity ID.
   * @param int $limit
   *   Maximum number of revisions to return.
   *
   * @return array
   *   Revision history data.
   */
  public function getModerationHistory(string $entityType, int $entityId, int $limit = 50): array {
    $storage = $this->entityTypeManager->getStorage($entityType);
    $entity = $storage->load($entityId);
    if ($entity && ($denied = EntityAccess::denied($entity, 'view')) !== NULL) {
      return $denied;
    }

    if (!$entity) {
      return ['success' => FALSE, 'error' => "Entity of type '$entityType' with ID $entityId not found."];
    }

    // Check if entity is moderated.
    if (!$this->moderationInformation->isModeratedEntity($entity)) {
      return ['success' => FALSE, 'error' => "Entity is not under content moderation."];
    }

    // Get entity type definition.
    $entityTypeDefinition = $this->entityTypeManager->getDefinition($entityType);
    if (!$entityTypeDefinition->isRevisionable()) {
      return ['success' => FALSE, 'error' => "Entity type '$entityType' does not support revisions."];
    }

    // Get the workflow for this entity.
    $workflow = $this->moderationInformation->getWorkflowForEntity($entity);
    $typePlugin = $workflow ? $workflow->getTypePlugin() : NULL;

    // The log messages are the revision history, which core shows on the
    // Revisions tab of a node, media item, block or term only to "view all
    // revisions" (or the type's own permission): they were shown to anyone
    // who may see the item (audit of 1.0.0-beta43). A type whose access
    // does not know the operation keeps them for its administrators.
    $logs = EntityAccess::denied($entity, 'view all revisions') === NULL;

    // Query revisions.
    $revisionIds = $storage->getQuery()
      ->accessCheck(TRUE)
      ->allRevisions()
      ->condition($entityTypeDefinition->getKey('id'), $entityId)
      ->sort($entityTypeDefinition->getKey('revision'), 'DESC')
      ->range(0, $limit)
      ->execute();

    $revisions = [];
    foreach ($revisionIds as $revisionId => $entityIdResult) {
      $revision = $storage->loadRevision($revisionId);

      if (!$revision) {
        continue;
      }

      $moderationState = NULL;
      $stateLabel = NULL;
      $isPublished = NULL;

      if ($revision->hasField('moderation_state') && !$revision->get('moderation_state')->isEmpty()) {
        $moderationState = $revision->get('moderation_state')->value;
        if ($typePlugin && $moderationState && $typePlugin->hasState($moderationState)) {
          $state = $typePlugin->getState($moderationState);
          $stateLabel = $state->label();
          $isPublished = $state->isPublishedState();
        }
      }

      $revisionData = [
        'revision_id' => $revisionId,
        'moderation_state' => $moderationState,
        'moderation_state_label' => $stateLabel,
        'is_published' => $isPublished,
        'is_current' => $revision->isDefaultRevision(),
      ];

      if ($revision instanceof RevisionLogInterface && $logs) {
        $revisionData['revision_log'] = $revision->getRevisionLogMessage();
        $revisionData['revision_created'] = date('Y-m-d H:i:s', (int) $revision->getRevisionCreationTime());
        $revisionData['revision_user'] = $revision->getRevisionUserId();
      }

      $revisions[] = $revisionData;
    }

    return [
      'success' => TRUE,
      'data' => [
        'entity_type' => $entityType,
        'entity_id' => $entityId,
        'label' => $entity->label(),
        'workflow_id' => $workflow ? $workflow->id() : NULL,
        'total_revisions' => count($revisions),
        'revisions' => $revisions,
      ],
    ];
  }

  /**
   * Puts content types under a workflow, or takes them out.
   *
   * A content type is in one workflow at most; one in another is refused.
   * A type is not taken out while its content waits in a state that is not
   * live: that content would be left in a state no workflow knows.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function setWorkflowTypes(string $workflowId, array $add, array $remove): array {
    // Drupal's own permission for it, as the workflow's edit page asks
    // (EntityAccess): a moderation-tool user took a type out of review.
    if (($denied = EntityAccess::permissionDenied('administer workflows', 'change which content types a workflow covers')) !== NULL) {
      return $denied;
    }
    if (!$this->accessManager->canWrite('structure')) {
      return $this->accessManager->getWriteAccessDenied();
    }
    $workflow = $this->entityTypeManager->getStorage('workflow')->load($workflowId);
    if ($workflow === NULL || $workflow->getTypePlugin()->getPluginId() !== 'content_moderation') {
      return [
        'success' => FALSE,
        'error' => "Workflow '$workflowId' is not a content moderation workflow of this site.",
      ];
    }
    if ($add === [] && $remove === []) {
      return ['success' => FALSE, 'error' => 'Give add or remove: content types by machine name. Nothing was changed.'];
    }
    $type = $workflow->getTypePlugin();
    $types = array_keys($this->entityTypeManager->getStorage('node_type')->loadMultiple());
    foreach (array_merge($add, $remove) as $bundle) {
      if (!in_array($bundle, $types, TRUE)) {
        return [
          'success' => FALSE,
          'error' => "'$bundle' is not a content type. There are: " . implode(', ', $types) . '. Nothing was changed.',
        ];
      }
    }
    foreach ($add as $bundle) {
      $in = $this->moderationInformation->getWorkflowForEntityTypeAndBundle('node', $bundle);
      if ($in !== NULL && $in->id() !== $workflow->id()) {
        return [
          'success' => FALSE,
          'error' => "'$bundle' is under the workflow '{$in->id()}' already; a content type is in one workflow. Take it out of that one first. Nothing was changed.",
        ];
      }
    }
    foreach ($remove as $bundle) {
      if (!$type->appliesToEntityTypeAndBundle('node', $bundle)) {
        continue;
      }
      $waiting = [];
      foreach ($type->getStates() as $stateId => $state) {
        if (!$state->isPublishedState() && !$state->isDefaultRevisionState()) {
          $waiting[] = $stateId;
        }
      }
      $count = $waiting === [] ? 0 : $this->waitingOf($workflowId, $bundle, $waiting);
      if ($count > 0) {
        return [
          'success' => FALSE,
          'error' => "$count items of '$bundle' wait in a state that is not live (" . implode(', ', $waiting) . '). Publish or archive them first (mcp_moderation_review_queue lists them), or they are left in a state no workflow knows. Nothing was changed.',
        ];
      }
    }
    $added = [];
    foreach ($add as $bundle) {
      if (!$type->appliesToEntityTypeAndBundle('node', $bundle)) {
        $type->addEntityTypeAndBundle('node', $bundle);
        $added[] = $bundle;
      }
    }
    $removed = [];
    foreach ($remove as $bundle) {
      if ($type->appliesToEntityTypeAndBundle('node', $bundle)) {
        $type->removeEntityTypeAndBundle('node', $bundle);
        $removed[] = $bundle;
      }
    }
    $workflow->save();
    $this->auditLogger->logSuccess('set_workflow_types', 'workflow', $workflowId, [
      'added' => $added,
      'removed' => $removed,
    ]);
    $now = $type->getBundlesForEntityType('node');
    return [
      'success' => TRUE,
      'data' => [
        'workflow' => $workflowId,
        'content_types' => array_values($now),
        'message' => "The workflow '$workflowId' now covers: " . ($now === [] ? 'no content type' : implode(', ', $now)) . '.' . ($added !== [] ? ' Put in: ' . implode(', ', $added) . '. Their content starts in the state its published status gives.' : '') . ($removed !== [] ? ' Taken out: ' . implode(', ', $removed) . '.' : ''),
      ],
    ];
  }

  /**
   * How many nodes of a content type wait in one of the given states.
   *
   * The waiting ones first (few), then their type, a part at a time.
   */
  private function waitingOf(string $workflowId, string $bundle, array $states): int {
    $rows = $this->entityTypeManager->getStorage('content_moderation_state')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->latestRevision()
      ->condition('workflow', $workflowId)
      ->condition('content_entity_type_id', 'node')
      ->condition('moderation_state', $states, 'IN')
      ->groupBy('content_entity_id')
      ->execute();
    $count = 0;
    foreach (array_chunk(array_column($rows, 'content_entity_id'), self::ID_CHUNK) as $ids) {
      $count += (int) $this->entityTypeManager->getStorage('node')->getQuery()
        ->accessCheck(FALSE)
        ->condition('nid', $ids, 'IN')
        ->condition('type', $bundle)
        ->count()
        ->execute();
    }
    return $count;
  }

  /**
   * What waits for a person in each workflow, and who may act on it.
   *
   * A state waits when it is neither published nor a default revision
   * (draft or review, not published or archived). Its content comes oldest
   * first, with the moves out of the state and the roles that may make
   * each.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function getReviewQueue(?string $workflowId = NULL, int $limit = 50): array {
    $ids = $workflowId !== NULL && $workflowId !== '' ? [$workflowId] : NULL;
    $workflows = $this->entityTypeManager->getStorage('workflow')->loadMultiple($ids);
    $workflows = array_filter($workflows, static fn($w) => $w->getTypePlugin()->getPluginId() === 'content_moderation');
    if ($workflows === [] && $ids !== NULL) {
      return [
        'success' => FALSE,
        'error' => "Workflow '$workflowId' is not a content moderation workflow of this site.",
      ];
    }
    if ($workflows === []) {
      // Nothing to wait in is nothing waiting, not a failure.
      return [
        'success' => TRUE,
        'data' => [
          'total' => 0,
          'queue' => [],
          'message' => 'This site has no content moderation workflow: nothing waits for a person.',
        ],
      ];
    }
    // Which role may do what is on the permissions page.
    $roles = EntityAccess::permissionDenied('administer permissions', 'read which roles may move content') === NULL ? $this->entityTypeManager->getStorage('user_role')->loadMultiple() : NULL;
    $queue = [];
    $total = 0;
    foreach ($workflows as $workflow) {
      $type = $workflow->getTypePlugin();
      foreach ($type->getStates() as $stateId => $state) {
        if ($state->isPublishedState() || $state->isDefaultRevisionState()) {
          continue;
        }
        $content = $this->getContentByState((string) $workflow->id(), (string) $stateId, $limit);
        $items = $content['data']['content'] ?? [];
        if ($items === []) {
          continue;
        }
        $order = static fn(array $item): array => [$item['changed'] ?? '', $item['entity_id']];
        usort($items, static fn($a, $b) => $order($a) <=> $order($b));
        $transitions = [];
        foreach ($type->getTransitionsForState((string) $stateId) as $transition) {
          $permission = 'use ' . $workflow->id() . ' transition ' . $transition->id();
          $may = [];
          foreach ($roles ?? [] as $role) {
            if ($role->isAdmin() || $role->hasPermission($permission)) {
              $may[] = (string) $role->id();
            }
          }
          $transitions[] = [
            'id' => $transition->id(),
            'label' => (string) $transition->label(),
            'to' => $transition->to()->id(),
          ] + ($roles === NULL ? [] : ['roles' => $may]);
        }
        $total += (int) ($content['data']['total'] ?? count($items));
        $queue[] = [
          'workflow' => (string) $workflow->id(),
          'state' => (string) $stateId,
          'label' => (string) $state->label(),
          'total' => (int) ($content['data']['total'] ?? count($items)),
          'items' => $items,
          'transitions' => $transitions,
        ];
      }
    }
    return [
      'success' => TRUE,
      'data' => [
        'total' => $total,
        'queue' => $queue,
        'message' => $total === 0 ? 'Nothing waits for a person.' : "$total items wait for a person, by state, oldest first. mcp_moderation_set_state moves one on.",
      ],
    ];
  }

  /**
   * Get content in a specific moderation state.
   *
   * @param string $workflowId
   *   The workflow ID.
   * @param string $state
   *   The moderation state.
   * @param int $limit
   *   Maximum number of entities to return.
   *
   * @return array
   *   Content data.
   */
  public function getContentByState(string $workflowId, string $state, int $limit = 50): array {
    $workflow = $this->entityTypeManager->getStorage('workflow')->load($workflowId);

    if (!$workflow) {
      return ['success' => FALSE, 'error' => "Workflow '$workflowId' not found."];
    }

    $typePlugin = $workflow->getTypePlugin();

    if ($typePlugin->getPluginId() !== 'content_moderation') {
      return ['success' => FALSE, 'error' => "Workflow '$workflowId' is not a content moderation workflow."];
    }

    // Validate state exists.
    if (!$typePlugin->hasState($state)) {
      $availableStates = array_keys($typePlugin->getStates());
      return [
        'success' => FALSE,
        'error' => "State '$state' does not exist in workflow. Available states: " . implode(', ', $availableStates),
      ];
    }

    $stateInfo = $typePlugin->getState($state);

    $results = [];
    $totalCount = 0;

    // Get entity types and bundles using this workflow.
    foreach ($typePlugin->getEntityTypes() as $entityTypeId) {
      $bundles = $typePlugin->getBundlesForEntityType($entityTypeId);

      if (empty($bundles)) {
        continue;
      }

      $storage = $this->entityTypeManager->getStorage($entityTypeId);
      $entityTypeDefinition = $this->entityTypeManager->getDefinition($entityTypeId);

      // The state is not stored on the content: "moderation_state" is a
      // computed field and no query can filter on it. Content Moderation
      // keeps the state in entities of its own, one per item and language.
      // An item counts under the state of its newest revision, so content
      // that is published with a newer draft waiting is listed as a draft.
      // The state is per language: a French draft under an English page
      // that is live lists the item, and says it is the French one.
      $rows = $this->entityTypeManager->getStorage('content_moderation_state')->getAggregateQuery()
        ->accessCheck(FALSE)
        ->latestRevision()
        ->condition('workflow', $workflowId)
        ->condition('moderation_state', $state)
        ->condition('content_entity_type_id', $entityTypeId)
        ->groupBy('content_entity_id')
        ->groupBy('langcode')
        ->execute();
      $languagesOf = [];
      foreach ($rows as $row) {
        $languagesOf[$row['content_entity_id']][] = (string) $row['langcode'];
      }
      $contentIds = array_keys($languagesOf);
      if (empty($contentIds)) {
        continue;
      }
      sort($contentIds);

      // One IN list of every id broke the database's limit on a big site
      // (SQLite takes about 32,000 values, PostgreSQL 65,535): a part at a
      // time, counted whole, listed up to the limit, in id order.
      $entityIds = [];
      foreach (array_chunk($contentIds, self::ID_CHUNK) as $chunk) {
        $query = $storage->getQuery()
          ->accessCheck(TRUE)
          ->condition($entityTypeDefinition->getKey('id'), $chunk, 'IN');
        if ($bundleKey = $entityTypeDefinition->getKey('bundle')) {
          $query->condition($bundleKey, $bundles, 'IN');
        }
        // Drafts the user may not see are not in the count either.
        if ($entityTypeId === 'node') {
          EntityAccess::onlyVisibleNodes($query);
        }
        $totalCount += (int) (clone $query)->count()->execute();
        if (count($entityIds) < $limit) {
          $entityIds = array_merge($entityIds, array_values($query->sort($entityTypeDefinition->getKey('id'))->range(0, $limit - count($entityIds))->execute()));
        }
      }

      foreach ($entityIds as $entityId) {
        // Show the newest revision, the one the state belongs to. For
        // published content with a draft waiting, that is the draft.
        $revisionId = $storage instanceof RevisionableStorageInterface ? $storage->getLatestRevisionId($entityId) : NULL;
        $entity = $revisionId ? $storage->loadRevision($revisionId) : $storage->load($entityId);
        // The languages in this state, as Drupal's own moderation_state
        // field gives them for the newest revision: on Drupal 10 the query
        // above also returns a language whose newest state is another one.
        $languages = $languagesOf[$entityId] ?? [];
        if ($entity instanceof TranslatableInterface && $entity->hasField('moderation_state')) {
          $inState = [];
          foreach (array_keys($entity->getTranslationLanguages()) as $langcode) {
            if ($entity->getTranslation($langcode)->get('moderation_state')->value === $state) {
              $inState[] = (string) $langcode;
            }
          }
          $languages = $inState ?: $languages;
        }
        // The translation in this state, for its title and link.
        if ($entity instanceof TranslatableInterface && $languages !== [] && !in_array($entity->language()->getId(), $languages, TRUE) && $entity->hasTranslation($languages[0])) {
          $entity = $entity->getTranslation($languages[0]);
        }
        if (!$entity || !$entity->access('view')) {
          // Nor the draft of a live page, which the count above let in.
          $totalCount--;
          continue;
        }
        $entityData = [
          'entity_type' => $entityTypeId,
          'entity_id' => $entity->id(),
          'bundle' => $entity->bundle(),
          'label' => $entity->label(),
          'languages' => $languages,
        ];

        // Add URL if available.
        if ($entity->hasLinkTemplate('canonical')) {
          try {
            $entityData['url'] = $entity->toUrl()->toString();
          }
          catch (\Exception $e) {
            // URL generation failed, skip.
          }
        }

        // Add changed time if available.
        if ($entity->hasField('changed')) {
          $changed = $entity->get('changed')->value;
          $entityData['changed'] = $changed ? date('Y-m-d H:i:s', (int) $changed) : NULL;
        }

        $results[] = $entityData;
      }
    }

    return [
      'success' => TRUE,
      'data' => [
        'workflow_id' => $workflowId,
        'workflow_label' => $workflow->label(),
        'state' => $state,
        'state_label' => $stateInfo->label(),
        'total' => $totalCount,
        'content' => $results,
      ],
    ];
  }

}
