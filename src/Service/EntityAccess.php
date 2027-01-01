<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Entity\FieldableEntityInterface;

/**
 * Drupal's own access check for an entity a tool acts on.
 *
 * The content, media, scheduler, metatag, clone, moderation, user and
 * batch tools checked the connection's scope and the tool's permission,
 * not the entity: a user who may not edit a node edited it through a
 * tool. Since 1.0.0-beta42 the webform, menu, redirect, view, image style,
 * block, role and field tools ask it too: for config Drupal's access is
 * the admin permission of its type ("administer menu", "administer
 * views"), which the tool permission ("mcp_tools use menus") stood in
 * for. Now a tool may do to an entity what its user may do in Drupal, on
 * a site with access.entity_access (new sites; a site that updates keeps
 * the old way until someone ticks it).
 */
final class EntityAccess {

  /**
   * The refusal when the current user may not do $operation, or NULL.
   */
  public static function denied(object $entity, string $operation): ?array {
    // No site, nothing to ask: a unit test's stand-in goes through, as
    // before. On a site, what is not an entity is refused: its access
    // cannot be asked, and a check that cannot be made does not let it by.
    if (!self::applies()) {
      return NULL;
    }
    if (!$entity instanceof EntityInterface) {
      return self::refusal(sprintf('Drupal\'s access to this %s cannot be asked.', get_debug_type($entity)));
    }
    if ($entity->access($operation)) {
      return NULL;
    }
    return self::refusal(sprintf('This user may not %s %s %s.', $operation, $entity->getEntityTypeId(), $entity->id()));
  }

  /**
   * The refusal when the current user may not create one, or NULL.
   */
  public static function createDenied(string $entityTypeId, ?string $bundle = NULL): ?array {
    if (!self::applies()) {
      return NULL;
    }
    $handler = \Drupal::entityTypeManager()->getAccessControlHandler($entityTypeId);
    if ($handler->createAccess($bundle)) {
      return NULL;
    }
    return self::refusal(sprintf('This user may not create %s%s.', $entityTypeId, $bundle !== NULL ? " of type $bundle" : ''));
  }

  /**
   * The refusal when the current user lacks a permission, or NULL.
   *
   * For what has no entity to ask, where Drupal's own access for it is that
   * permission: a new field is "administer node fields", as core's field
   * storage access asks it, and the log is "access site reports", as its
   * page asks. With several permissions one of them is enough.
   *
   * @param string|string[] $permission
   *   The permission, or those of which one is enough.
   * @param string $doing
   *   What the user wanted to do, after "may not".
   */
  public static function permissionDenied(string|array $permission, string $doing): ?array {
    if (!self::applies()) {
      return NULL;
    }
    foreach ((array) $permission as $enough) {
      if (\Drupal::currentUser()->hasPermission($enough)) {
        return NULL;
      }
    }
    return self::refusal(sprintf('This user may not %s: that needs the permission "%s".', $doing, implode('" or "', (array) $permission)));
  }

  /**
   * The refusal when the current user may not set these fields, or NULL.
   *
   * Drupal's field access: on a node, the owner, the published status, the
   * dates, promote and sticky are for "administer nodes", as on the node
   * form. The tools checked the entity and took every field given.
   *
   * @param object $entity
   *   The entity, new or loaded.
   * @param string[] $fieldNames
   *   The fields the call sets.
   */
  public static function fieldsDenied(object $entity, array $fieldNames): ?array {
    // Anything without fields (a stand-in in a unit test) has none to check.
    if (!$entity instanceof FieldableEntityInterface) {
      return NULL;
    }
    $fieldNames = array_values(array_unique($fieldNames));
    // Which entity it is, is no matter of access: refused on every site.
    $denied = self::applies()
      ? EntityValidation::notEditable($entity, $fieldNames, \Drupal::currentUser())
      : array_values(array_intersect($fieldNames, EntityValidation::identity($entity)));
    if ($denied === []) {
      return NULL;
    }
    return self::refusal(sprintf('This user may not set %s on %s.', implode(', ', $denied), $entity->getEntityTypeId()));
  }

  /**
   * Whether the current user may see what a field holds.
   *
   * Who may view an entity need not see every field of it (Field
   * Permissions, or a module's own rule). Asked by every tool that gives a
   * field's value back, or tells something of it (audit before 1.0.0).
   */
  public static function showsField(object $entity, string $field): bool {
    return !self::applies() || !$entity instanceof FieldableEntityInterface || !$entity->hasField($field) || $entity->get($field)->access('view');
  }

  /**
   * The refusal when the current user may not see a field, or NULL.
   */
  public static function fieldHidden(object $entity, string $field): ?array {
    if (self::showsField($entity, $field)) {
      return NULL;
    }
    return self::refusal(sprintf('This user may not view %s on this %s.', $field, $entity instanceof EntityInterface ? $entity->getEntityTypeId() : 'item'));
  }

  /**
   * Narrows a term query to the terms the current user may see, by status.
   *
   * As onlyVisibleNodes(): a term query leaves unpublished terms in, and
   * Drupal keeps those for "administer taxonomy".
   */
  public static function onlyVisibleTerms(QueryInterface $query): void {
    if (!self::applies() || \Drupal::currentUser()->hasPermission('administer taxonomy')) {
      return;
    }
    \Drupal::currentUser()->hasPermission('access content') ? $query->condition('status', 1) : $query->condition('tid', 0);
  }

  /**
   * Narrows a node query to the nodes the current user may see, by status.
   *
   * An entity query with accessCheck(TRUE) leaves unpublished nodes in on
   * a site without a node grants module: Drupal decides those by each
   * node's own view access, which a count or a list never asks. As node
   * access decides it: published for "access content", one's own
   * unpublished with "view own unpublished content", all with "bypass
   * node access" or "view any unpublished content". Callers check each
   * node they load as well; this keeps counts and pages honest.
   *
   * With a node grants module the query's own access check decides, drafts
   * a grant shows included: this leaves it to that (review of the audit
   * fixes).
   */
  public static function onlyVisibleNodes(QueryInterface $query): void {
    if (!self::applies() || \Drupal::moduleHandler()->hasImplementations('node_grants')) {
      return;
    }
    $account = \Drupal::currentUser();
    if ($account->hasPermission('bypass node access') || $account->hasPermission('view any unpublished content')) {
      return;
    }
    if (!$account->hasPermission('access content')) {
      $query->condition('nid', 0);
      return;
    }
    $visible = $query->orConditionGroup()->condition('status', 1);
    if ($account->isAuthenticated() && $account->hasPermission('view own unpublished content')) {
      $visible->condition($query->andConditionGroup()->condition('status', 0)->condition('uid', (int) $account->id()));
    }
    $query->condition($visible);
  }

  /**
   * Whether the site has tools follow entity access.
   */
  public static function applies(): bool {
    // No container is no running site (a unit test): nothing to ask.
    return \Drupal::hasContainer() && (bool) \Drupal::config('mcp_tools.settings')->get('access.entity_access');
  }

  /**
   * The answer of a refusal.
   */
  private static function refusal(string $message): array {
    return [
      'success' => FALSE,
      'error' => $message . ' Drupal decides this by the user\'s permissions, as on the site itself. No argument changes that.',
      'code' => 'ACCESS_DENIED',
    ];
  }

}
