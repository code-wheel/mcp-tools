<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_translate\Service;

use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\node\NodeInterface;

/**
 * Loads nodes and authorizes MCP translation operations, for any item.
 *
 * Separated from ContentTranslationService so the translation mechanics
 * (field copying, paragraph duplication) stay independent of the access
 * concern. The MCP translation tools otherwise rely only on the coarse
 * write scope; this enforces Drupal's bundle-granular content translation
 * permission — the permission this site uses to gate editorial translation —
 * so the MCP service account can only translate node types it is explicitly
 * granted (e.g. "translate article node").
 */
class ContentTranslationAccess {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected AuditLogger $auditLogger,
    protected ?ContentTranslationManagerInterface $translationManager = NULL,
  ) {}

  /**
   * Says no for a node whose content type is not enabled for translation.
   *
   * The API takes a translation of any node. A site whose owner has not
   * switched translation on for a content type has no page to see or edit
   * such a translation, so the tools do not make one.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to be translated.
   *
   * @return array<string, mixed>|null
   *   A legacy MCP error result, or NULL when the type is enabled.
   */
  public function checkTranslatable(NodeInterface $node): ?array {
    if ($this->translationManager === NULL || $this->translationManager->isEnabled('node', $node->bundle())) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => sprintf(
        "The content type '%s' is not enabled for translation, so node %d was not translated. A person enables it under Configuration, Content language and translation (/admin/config/regional/content-language).",
        $node->bundle(),
        $node->id(),
      ),
    ];
  }

  /**
   * Loads a node by ID, bypassing the entity cache.
   *
   * @param int $nid
   *   The node ID.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The node, or NULL if it does not exist.
   */
  public function loadNode(int $nid): ?NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');
    $storage->resetCache([$nid]);
    $node = $storage->load($nid);
    return $node instanceof NodeInterface ? $node : NULL;
  }

  /**
   * Checks whether the current user may translate the given item.
   *
   * The one rule for every translation tool: a node, a term, a menu link,
   * media or a block. Not the right to edit the item: Drupal's translation
   * pages let a translator translate what they may not edit.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The item to be translated.
   * @param string|null $operation
   *   'create' or 'update' for a write, which Drupal's translation handler
   *   decides where tools follow entity access; NULL for a read.
   *
   * @return array<string, mixed>|null
   *   A legacy MCP error result when access is denied, NULL when allowed.
   */
  public function checkTranslateAccess(ContentEntityInterface $entity, ?string $operation = NULL): ?array {
    $entityTypeId = $entity->getEntityTypeId();
    $permission = $entity->getEntityType()->getPermissionGranularity() === 'bundle'
      ? "translate {$entity->bundle()} {$entityTypeId}"
      : "translate {$entityTypeId}";
    // Where tools follow entity access, Drupal's translation handler decides
    // a write, as its translation forms do: it also asks "create content
    // translations" or "update content translations". Either refusal is
    // written to the log.
    $handler = $operation !== NULL && EntityAccess::applies() && $this->entityTypeManager->hasHandler($entityTypeId, 'translation')
      ? $this->entityTypeManager->getHandler($entityTypeId, 'translation')
      : NULL;

    // To read an item for translating, or to make a translation of it, the
    // user has to be able to see it: Drupal's page to add a translation asks
    // for that too. Without it a translator read an unpublished page, and
    // made a published copy of an unpublished term (found 2026-11-29).
    // Updating a translation does not ask it, there as here.
    if ($operation !== 'update' && EntityAccess::denied($entity, 'view') !== NULL) {
      $error = sprintf("Access denied: this user may not see this '%s' %s, and Drupal asks for that to read or translate it.", $entity->bundle(), $entityTypeId);
    }
    elseif ($handler !== NULL && method_exists($handler, 'getTranslationAccess') && !$handler->getTranslationAccess($entity, $operation)->isAllowed()) {
      $error = sprintf("Access denied: this user may not %s translations of this '%s' %s (Drupal asks for \"%s content translations\" and '%s' or 'translate any entity').", $operation, $entity->bundle(), $entityTypeId, $operation, $permission);
    }
    elseif (!$this->currentUser->hasPermission('translate any entity') && !$this->currentUser->hasPermission($permission)) {
      $error = sprintf("Access denied: translating a '%s' %s needs the permission '%s'.", $entity->bundle(), $entityTypeId, $permission);
    }
    else {
      return NULL;
    }

    $this->auditLogger->logFailure('translate_access_denied', $entityTypeId, (string) $entity->id(), [
      'bundle' => $entity->bundle(),
      'required_permission' => $permission,
    ] + ($operation !== NULL ? ['operation' => $operation] : []));
    return ['success' => FALSE, 'error' => $error, 'code' => 'ACCESS_DENIED'];
  }

}
