<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\RoleInterface;

/**
 * Says which roles hold permissions Drupal marks for trusted roles only.
 *
 * Granting such a permission to a role asks a person first, and giving an
 * account a role that has it did not: the same end by the other way (audit
 * before 1.0.0). The tools that give roles to accounts ask here.
 */
final class PowerfulRoles {

  /**
   * How many permissions of a role the question names.
   */
  private const NAMED = 5;

  /**
   * The roles that hold such a permission, each with those it holds.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param array $roleIds
   *   The roles.
   *
   * @return array<string, string[]>
   *   Permission names, by role.
   */
  public static function among(EntityTypeManagerInterface $entityTypeManager, array $roleIds): array {
    // No container is no running site (a unit test): nothing to ask.
    if (!\Drupal::hasContainer() || !\Drupal::hasService('user.permissions') || !$entityTypeManager->hasDefinition('user_role')) {
      return [];
    }
    $known = \Drupal::service('user.permissions')->getPermissions();
    $powerful = [];
    foreach (array_unique(array_filter($roleIds, 'is_string')) as $roleId) {
      $role = $entityTypeManager->getStorage('user_role')->load($roleId);
      if (!$role instanceof RoleInterface) {
        continue;
      }
      $held = array_values(array_filter($role->getPermissions(), static fn(string $permission): bool => !empty($known[$permission]['restrict access'])));
      if ($held !== []) {
        $powerful[$roleId] = $held;
      }
    }
    return $powerful;
  }

  /**
   * An account's name for the question, in quotes it cannot leave.
   *
   * The model chooses the name of an account it makes: with a quote, a new
   * line or 5,000 characters it wrote the question itself (review before
   * 1.0.0-beta55). Drupal takes none of these in a name.
   */
  public static function quoted(string $name): string {
    $name = preg_replace('/[\p{C}\p{Zl}\p{Zp}"\x{201C}\x{201D}]/u', '?', $name) ?? '?';
    return '"' . (mb_strlen($name) > 60 ? mb_substr($name, 0, 60) . '...' : $name) . '"';
  }

  /**
   * The question before such roles are given, or NULL when there are none.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param array $roleIds
   *   The roles the call gives.
   * @param string $who
   *   Who gets them, such as 'The account "ann"'.
   */
  public static function question(EntityTypeManagerInterface $entityTypeManager, array $roleIds, string $who): ?string {
    $parts = [];
    foreach (self::among($entityTypeManager, $roleIds) as $roleId => $held) {
      $more = count($held) - self::NAMED;
      $parts[] = sprintf('"%s" (%s%s)', $roleId, implode(', ', array_slice($held, 0, self::NAMED)), $more > 0 ? " and $more more" : '');
    }
    if ($parts === []) {
      return NULL;
    }
    return sprintf('%s would get %s with permissions that Drupal marks for trusted roles only: %s.', $who, count($parts) === 1 ? 'a role' : 'roles', implode('; ', $parts));
  }

}
