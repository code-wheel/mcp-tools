<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Service;

use Drupal\mcp_tools\Mcp\ToolNameSuggester;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\AdminRoles;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\ControlledAccounts;
use Drupal\mcp_tools\Service\PermissionText;
use Drupal\user\Entity\Role;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;

/**
 * Service for managing roles and permissions.
 */
class RoleService {

  /**
   * Dangerous permissions that cannot be granted via MCP.
   *
   * SECURITY: This list prevents privilege escalation attacks.
   * Any permission that could allow bypassing MCP security controls
   * or granting elevated access should be included here.
   */
  protected const DANGEROUS_PERMISSIONS = [
    // Core administration permissions.
    'administer permissions',
    'administer users',
    'administer site configuration',
    'administer modules',
    'administer software updates',
    'administer themes',
    'administer menu',
    // Access bypass permissions.
    'bypass node access',
    'access all views',
    // Configuration management.
    'synchronize configuration',
    'import configuration',
    'export configuration',
    // User management.
    'cancel account',
    'select account cancellation method',
    // Translation (can modify any content).
    'translate interface',
    // URL/path manipulation.
    'administer url aliases',
    'create url aliases',
    // Block administration.
    'administer blocks',
    // Views administration.
    'administer views',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PermissionHandlerInterface $permissionHandler,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ?AccountInterface $currentUser = NULL,
  ) {}

  /**
   * List all roles.
   *
   * @return array
   *   Result with list of roles.
   */
  public function listRoles(): array {
    try {
      $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple();
      $result = [];

      foreach ($roles as $role) {
        // Count users with this role.
        $userCount = 0;
        // Anonymous and authenticated are special - don't count.
        if (!in_array($role->id(), ['anonymous', 'authenticated'])) {
          $userCount = $this->entityTypeManager->getStorage('user')
            ->getQuery()
            ->accessCheck(FALSE)
            ->condition('roles', $role->id())
            ->count()
            ->execute();
        }

        $permissions = $role->getPermissions();

        $result[] = [
          'id' => $role->id(),
          'label' => $role->label(),
          'weight' => (int) $role->getWeight(),
          'is_admin' => $role->isAdmin(),
          'permission_count' => count($permissions),
          'user_count' => (int) $userCount,
        ];
      }

      // Sort by weight.
      usort($result, fn($a, $b) => $a['weight'] <=> $b['weight']);

      return [
        'success' => TRUE,
        'data' => [
          'roles' => $result,
          'total' => count($result),
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to list roles: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Get role permissions.
   *
   * @param string $id
   *   Role machine name.
   *
   * @return array
   *   Result with role details and permissions.
   */
  public function getRolePermissions(string $id): array {
    try {
      $role = $this->entityTypeManager->getStorage('user_role')->load($id);

      if (!$role) {
        return [
          'success' => FALSE,
          'error' => "Role '$id' not found. Use mcp_structure_list_roles to see available roles.",
        ];
      }

      $rolePermissions = $role->getPermissions();
      $allPermissions = $this->permissionHandler->getPermissions();

      // Group permissions by provider.
      $permissionsByProvider = [];
      foreach ($rolePermissions as $permission) {
        if (isset($allPermissions[$permission])) {
          $provider = $allPermissions[$permission]['provider'] ?? 'unknown';
          $permissionsByProvider[$provider][] = [
            'id' => $permission,
            'title' => PermissionText::plain($allPermissions[$permission]['title'] ?? $permission),
            'description' => PermissionText::plain($allPermissions[$permission]['description'] ?? ''),
            'restrict_access' => !empty($allPermissions[$permission]['restrict access']),
          ];
        }
        else {
          // Permission exists on role but not in system (orphaned).
          $permissionsByProvider['_orphaned'][] = [
            'id' => $permission,
            'title' => $permission,
            'description' => 'Permission no longer exists in system',
            'restrict_access' => FALSE,
          ];
        }
      }

      // Sort providers and permissions.
      ksort($permissionsByProvider);
      foreach ($permissionsByProvider as &$perms) {
        usort($perms, fn($a, $b) => strcasecmp($a['title'], $b['title']));
      }

      return [
        'success' => TRUE,
        'data' => [
          'id' => $role->id(),
          'label' => $role->label(),
          'is_admin' => $role->isAdmin(),
          'permissions' => $rolePermissions,
          'permissions_by_provider' => $permissionsByProvider,
          'permission_count' => count($rolePermissions),
          'admin_path' => "/admin/people/roles/manage/$id",
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to get role permissions: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Create a new role.
   *
   * @param string $id
   *   Machine name.
   * @param string $label
   *   Human-readable name.
   * @param array $permissions
   *   Optional initial permissions to grant.
   *
   * @return array
   *   Result with success status.
   */
  public function createRole(string $id, string $label, array $permissions = []): array {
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

    // Check reserved role IDs.
    if (in_array($id, ['anonymous', 'authenticated', 'administrator'])) {
      return [
        'success' => FALSE,
        'error' => "Role ID '$id' is reserved.",
      ];
    }

    // Check if role exists.
    $existing = $this->entityTypeManager->getStorage('user_role')->load($id);
    if ($existing) {
      return [
        'success' => FALSE,
        'error' => "Role '$id' already exists.",
      ];
    }

    // Validate permissions.
    $validationResult = $this->validatePermissions($permissions);
    if (!$validationResult['valid']) {
      return [
        'success' => FALSE,
        'error' => $validationResult['error'],
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('user_role')) !== NULL) {
      return $denied;
    }

    try {
      $role = Role::create([
        'id' => $id,
        'label' => $label,
      ]);
      $role->save();

      // Grant initial permissions.
      $grantedPermissions = [];
      foreach ($permissions as $permission) {
        $role->grantPermission($permission);
        $grantedPermissions[] = $permission;
      }
      if (!empty($permissions)) {
        $role->save();
      }

      [$trail, $note] = $this->restrictedTrail($validationResult['restricted']);
      // With a permission for trusted roles only the line is one a person
      // should look at.
      $log = $trail === [] ? 'logSuccess' : 'logSensitive';
      $this->auditLogger->$log('create_role', 'user_role', $id, [
        'label' => $label,
        'permissions' => $grantedPermissions,
      ] + $trail);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'label' => $label,
          'permissions_granted' => $grantedPermissions,
          'message' => "Role '$label' ($id) created successfully." . $note,
          'admin_path' => "/admin/people/roles/manage/$id",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_role', 'user_role', $id, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to create role: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Delete a role.
   *
   * @param string $id
   *   Role machine name.
   *
   * @return array
   *   Result with success status.
   */
  public function deleteRole(string $id): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Prevent deletion of core roles.
    if (in_array($id, ['anonymous', 'authenticated'])) {
      return [
        'success' => FALSE,
        'error' => "Cannot delete core role '$id'.",
      ];
    }

    // And of an administrator role, by its flag or by its name: with it
    // go the rights of every administrator but user 1.
    if (AdminRoles::isAdmin($this->entityTypeManager, $id)) {
      return [
        'success' => FALSE,
        'error' => "Cannot delete the administrator role '$id' via MCP.",
      ];
    }

    $role = $this->entityTypeManager->getStorage('user_role')->load($id);

    if (!$role) {
      return [
        'success' => FALSE,
        'error' => "Role '$id' not found. Use mcp_structure_list_roles to see available roles.",
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): before any
    // count, which a refused caller is not told.
    if (($denied = EntityAccess::denied($role, 'delete')) !== NULL) {
      return $denied;
    }

    // Count users with this role.
    // SECURITY NOTE: accessCheck(FALSE) is intentional here.
    // This is a system-level count query to inform about role usage.
    // We need to count ALL users with this role, not just those the
    // current user can view, to provide accurate usage information.
    $userCount = $this->entityTypeManager->getStorage('user')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('roles', $id)
      ->count()
      ->execute();
    if (($refusal = ContentAtStake::refusal($this->accessManager, (int) $userCount, 'user accounts that have this role')) !== NULL) {
      return $refusal;
    }

    try {
      $label = $role->label();
      // What Drupal deletes or changes with the role: a view only this
      // role may see, a block shown to it. Asked before the delete.
      $dependents = ConfigDependents::of($role);
      $role->delete();

      $this->auditLogger->logSuccess('delete_role', 'user_role', $id, [
        'label' => $label,
        'affected_users' => (int) $userCount,
      ] + ConfigDependents::names($dependents));

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'message' => "Role '$label' ($id) deleted successfully." . ConfigDependents::after($dependents),
          'affected_users' => (int) $userCount,
        ] + ConfigDependents::names($dependents),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_role', 'user_role', $id, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to delete role: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Grant permissions to a role.
   *
   * @param string $roleId
   *   Role machine name.
   * @param array $permissions
   *   Permissions to grant.
   *
   * @return array
   *   Result with success status.
   */
  public function grantPermissions(string $roleId, array $permissions): array {
    if (!$this->accessManager->canWrite('structure')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $role = $this->entityTypeManager->getStorage('user_role')->load($roleId);

    if (!$role) {
      return [
        'success' => FALSE,
        'error' => "Role '$roleId' not found. Use mcp_structure_list_roles to see available roles.",
      ];
    }

    // Validate permissions.
    $validationResult = $this->validatePermissions($permissions, $roleId);
    if (!$validationResult['valid']) {
      return [
        'success' => FALSE,
        'error' => $validationResult['error'],
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($role, 'update')) !== NULL) {
      return $denied;
    }

    try {
      $granted = [];
      $alreadyHad = [];

      foreach ($permissions as $permission) {
        if ($role->hasPermission($permission)) {
          $alreadyHad[] = $permission;
        }
        else {
          $role->grantPermission($permission);
          $granted[] = $permission;
        }
      }

      if (!empty($granted)) {
        $role->save();
      }

      [$trail, $note] = $this->restrictedTrail(array_values(array_intersect($granted, $validationResult['restricted'])));
      $log = $trail === [] ? 'logSuccess' : 'logSensitive';
      $this->auditLogger->$log('grant_permissions', 'user_role', $roleId, [
        'granted' => $granted,
        'already_had' => $alreadyHad,
      ] + $trail);

      return [
        'success' => TRUE,
        'data' => [
          'role' => $roleId,
          'granted' => $granted,
          'already_had' => $alreadyHad,
          'message' => count($granted) . ' permission(s) granted to ' . $role->label() . '.' . $note,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('grant_permissions', 'user_role', $roleId, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to grant permissions: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Revoke permissions from a role.
   *
   * @param string $roleId
   *   Role machine name.
   * @param array $permissions
   *   Permissions to revoke.
   *
   * @return array
   *   Result with success status.
   */
  public function revokePermissions(string $roleId, array $permissions): array {
    if (!$this->accessManager->canWrite('structure')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $role = $this->entityTypeManager->getStorage('user_role')->load($roleId);

    if (!$role) {
      return [
        'success' => FALSE,
        'error' => "Role '$roleId' not found. Use mcp_structure_list_roles to see available roles.",
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($role, 'update')) !== NULL) {
      return $denied;
    }

    try {
      $revoked = [];
      $didntHave = [];

      foreach ($permissions as $permission) {
        if ($role->hasPermission($permission)) {
          $role->revokePermission($permission);
          $revoked[] = $permission;
        }
        else {
          $didntHave[] = $permission;
        }
      }

      if (!empty($revoked)) {
        $role->save();
      }

      $this->auditLogger->logSuccess('revoke_permissions', 'user_role', $roleId, [
        'revoked' => $revoked,
        'didnt_have' => $didntHave,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'role' => $roleId,
          'revoked' => $revoked,
          'didnt_have' => $didntHave,
          'message' => count($revoked) . ' permission(s) revoked from ' . $role->label() . '.',
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('revoke_permissions', 'user_role', $roleId, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to revoke permissions: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Whether a permission of this role is one the connection can use.
   *
   * Its own user has the role, or an account it can act as.
   */
  protected function reachesTheCaller(string $roleId): bool {
    if ($this->currentUser === NULL) {
      return FALSE;
    }
    if (in_array($roleId, $this->currentUser->getRoles(), TRUE)) {
      return TRUE;
    }
    $controlled = ControlledAccounts::all();
    if ($controlled === []) {
      return FALSE;
    }
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple($controlled) as $user) {
      if (in_array($roleId, $user->getRoles(), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Why these permissions may not be given to this role, or NULL.
   *
   * The rules grantPermissions() holds to, for another tool that would
   * give them by another way: an undo that puts a role's permissions back.
   *
   * @param string[] $permissions
   *   The permissions that would come.
   * @param string $roleId
   *   The role.
   */
  public function refusalToGrant(array $permissions, string $roleId): ?string {
    if ($permissions === []) {
      return NULL;
    }
    $result = $this->validatePermissions(array_values($permissions), $roleId);
    return empty($result['valid']) ? (string) ($result['error'] ?? 'These permissions are not given by a tool.') : NULL;
  }

  /**
   * Validate permissions.
   *
   * @param array $permissions
   *   Permissions to validate.
   * @param string|null $roleId
   *   The role that would get them, when it is there already.
   *
   * @return array
   *   ['valid' => bool, 'error' => string|null, 'restricted' => string[]].
   *   'restricted' names the permissions for trusted roles only that the
   *   admin scope lets through, for the audit log.
   */
  protected function validatePermissions(array $permissions, ?string $roleId = NULL): array {
    $allPermissions = $this->permissionHandler->getPermissions();
    $invalid = [];
    $dangerous = [];
    $needAdminScope = [];
    $forEveryone = [];
    $raisesTheCaller = [];
    $restricted = [];
    $isOwn = $roleId !== NULL && $this->reachesTheCaller($roleId);

    foreach ($permissions as $permission) {
      if (!isset($allPermissions[$permission])) {
        $invalid[] = $permission;
      }
      elseif (in_array($permission, self::DANGEROUS_PERMISSIONS)) {
        $dangerous[] = $permission;
      }
      // MCP Tools' own permissions say which tools a user may call. A
      // session must not widen that for its own role, or for any other.
      elseif (str_starts_with((string) ($allPermissions[$permission]['provider'] ?? ''), 'mcp_tools')) {
        $dangerous[] = $permission;
      }
      // What Drupal itself marks "give to trusted roles only", of every
      // module, and not on the list above. The admin scope is the gate.
      elseif (!empty($allPermissions[$permission]['restrict access'])) {
        if (!$this->accessManager->hasScope(AccessManager::SCOPE_ADMIN)) {
          $needAdminScope[] = $permission;
        }
        // Not for the two roles that are every visitor and every logged-in
        // user.
        elseif (in_array($roleId, [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID], TRUE)) {
          $forEveryone[] = $permission;
        }
        elseif ($isOwn && !$this->currentUser->hasPermission($permission)) {
          $raisesTheCaller[] = $permission;
        }
        else {
          $restricted[] = $permission;
        }
      }
      // Not for every visitor or every logged-in user either, though core
      // does not mark them: a text format that lets script through (stored
      // script for anyone who may post), every account's mail, and editing
      // or deleting anyone's content (audit of beta43).
      elseif (in_array($roleId, [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID], TRUE) && $this->unsafeForEveryone($permission)) {
        $forEveryone[] = $permission;
      }
      // And a connection does not raise itself, by any permission: not for
      // a role its own user has, or an account it can act as, unless that
      // user has the permission already.
      elseif ($isOwn && !$this->currentUser->hasPermission($permission)) {
        $raisesTheCaller[] = $permission;
      }
    }

    if (!empty($invalid)) {
      // A permission of a type or vocabulary that is not there yet: Drupal
      // makes it with the type. Say that, not the closest other names.
      $missing = [];
      foreach ($invalid as $i => $permission) {
        if (($what = $this->missingBundle($permission)) !== NULL) {
          $missing[$what][] = $permission;
          unset($invalid[$i]);
        }
      }
      $said = [];
      foreach ($missing as $what => $names) {
        $said[] = sprintf('Drupal has no permission %s yet: there is %s. Create it first (%s), then grant its permissions.', implode(', ', array_map(static fn($n) => "'$n'", $names)), $what, str_starts_with($what, 'no vocabulary') ? 'mcp_structure_setup_taxonomy or mcp_structure_create_vocabulary' : (str_starts_with($what, 'no media type') ? 'a media type tool' : 'mcp_structure_create_content_type'));
      }
      if ($invalid !== []) {
        $said[] = 'Invalid permissions: ' . implode(', ', $invalid) . '. ' . $this->meant(array_values($invalid), $allPermissions);
      }
      return [
        'valid' => FALSE,
        'error' => implode(' ', $said),
      ];
    }

    $refused = [];
    if (!empty($dangerous)) {
      $refused[] = 'Cannot grant dangerous permissions via MCP: ' . implode(', ', $dangerous) . '. A person can grant them on the permissions page.';
    }
    if (!empty($needAdminScope)) {
      $refused[] = 'Not granted, these are for trusted roles only and need the admin scope: ' . implode(', ', $needAdminScope) . '.' . $this->narrowerHint($needAdminScope, $roleId);
    }
    if (!empty($forEveryone)) {
      $refused[] = 'Not granted to the role "' . $roleId . '", which is every visitor or every logged-in user. These are for trusted roles only: ' . implode(', ', $forEveryone) . '.';
    }
    if (!empty($raisesTheCaller)) {
      $refused[] = 'Not granted to the role "' . $roleId . '": the user this connection runs as has that role, or an account it made or whose address it set has it, and a connection does not raise itself. Its user lacks: ' . implode(', ', $raisesTheCaller) . '. A person can grant them on the permissions page.';
    }
    if (!empty($refused)) {
      return ['valid' => FALSE, 'error' => implode(' ', $refused)];
    }

    return ['valid' => TRUE, 'error' => NULL, 'restricted' => $restricted];
  }

  /**
   * Whether a permission is unsafe for every visitor or logged-in user.
   *
   * A text format that does not limit HTML, reading every account's mail,
   * and editing or deleting anyone's content: core marks none of them for
   * trusted roles only, and each is a way in when everyone has it.
   */
  public function unsafeForEveryone(string $permission): bool {
    if ($permission === 'view user email addresses' || preg_match('/^(edit|delete) any /', $permission) === 1) {
      return TRUE;
    }
    if (preg_match('/^use text format (.+)$/', $permission, $m) === 1) {
      $format = $this->entityTypeManager->getStorage('filter_format')->load($m[1]);
      if ($format === NULL) {
        return TRUE;
      }
      // Safe where HTML is limited or escaped.
      foreach (['filter_html', 'filter_html_escape'] as $filter) {
        if ($format->filters()->has($filter) && $format->filters($filter)->status) {
          return FALSE;
        }
      }
      return TRUE;
    }
    return FALSE;
  }

  /**
   * The permissions of a call that need a yes from a person first.
   *
   * Those are the permissions for trusted roles only that the call would
   * grant. A call that is refused anyway has none: nobody is asked to
   * confirm what does not happen.
   *
   * @param array $permissions
   *   The permissions the call names.
   * @param string $roleId
   *   The role that would get them.
   * @param bool $newRole
   *   Whether the call makes the role (TRUE) or adds to one (FALSE).
   *
   * @return string[]
   *   Their names.
   */
  public function restrictedToGrant(array $permissions, string $roleId, bool $newRole): array {
    $exists = $this->entityTypeManager->getStorage('user_role')->load($roleId) !== NULL;
    if ($exists === $newRole) {
      return [];
    }
    $validationResult = $this->validatePermissions($permissions, $newRole ? NULL : $roleId);
    return $validationResult['valid'] ? $validationResult['restricted'] : [];
  }

  /**
   * What a grant of permissions for trusted roles only adds to the trail.
   *
   * @param string[] $restricted
   *   Those of the granted permissions that are for trusted roles only.
   *
   * @return array
   *   The detail for the audit line, and the sentence for the answer.
   */
  protected function restrictedTrail(array $restricted): array {
    if ($restricted === []) {
      return [[], ''];
    }
    return [
      ['restrict_access' => $restricted],
      ' Drupal marks these for trusted roles only: ' . implode(', ', $restricted) . '. The audit log names them.',
    ];
  }

  /**
   * What is missing for a permission Drupal makes with a bundle, or NULL.
   *
   * "create recipe content" exists once the type "recipe" does, and so on
   * for vocabularies and media types. NULL when the name is not of that
   * shape, or the bundle is there (then the name itself is wrong).
   */
  private function missingBundle(string $permission): ?string {
    $verbs = '(?:create|edit own|edit any|delete own|delete any|view|revert|delete)';
    $shapes = [
      ['/^' . $verbs . ' ([a-z0-9_]+) (?:content|revisions)$/', 'node_type', 'no content type'],
      ['/^(?:create|edit|delete) terms in ([a-z0-9_]+)$/', 'taxonomy_vocabulary', 'no vocabulary'],
      ['/^' . $verbs . ' ([a-z0-9_]+) media(?: revisions)?$/', 'media_type', 'no media type'],
    ];
    foreach ($shapes as [$pattern, $bundleType, $what]) {
      // A word of a permission's name is no bundle: "delete any content".
      if (preg_match($pattern, $permission, $m) && !in_array($m[1], ['any', 'own', 'all', 'published', 'unpublished'], TRUE) && $this->entityTypeManager->hasDefinition($bundleType)) {
        $storage = $this->entityTypeManager->getStorage($bundleType);
        if ($storage->load($m[1]) !== NULL) {
          return NULL;
        }
        // The ones there are, for a name that was nearly right.
        $there = array_slice(array_map('strval', array_keys($storage->loadMultiple())), 0, 10);
        return "$what '{$m[1]}'" . ($there === [] ? '' : ' (there are: ' . implode(', ', $there) . ')');
      }
    }
    return NULL;
  }

  /**
   * For a refused permission over all content, the narrower ones to grant.
   *
   * A model that wants a role to edit one type asks for "administer nodes";
   * told only that it is refused, it gave up on the role (benchmark,
   * 2026-12-07). The type's own permissions are what it meant. (Core does
   * not mark "administer taxonomy" for trusted roles: it is granted.)
   */
  private function narrowerHint(array $refused, ?string $roleId = NULL): string {
    $hint = '';
    if (array_intersect($refused, ['administer nodes', 'bypass node access']) && $this->entityTypeManager->hasDefinition('node_type')) {
      $types = array_slice(array_map('strval', array_keys($this->entityTypeManager->getStorage('node_type')->loadMultiple())), 0, 5);
      // Not editing anyone's content for every visitor or logged-in user:
      // validatePermissions() refuses that there.
      $everyone = in_array($roleId, [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID], TRUE);
      $grant = $everyone ? 'create %1$s content, edit own %1$s content' : 'create %1$s content, edit own %1$s content, edit any %1$s content';
      $hint .= $types === []
        ? ' For content of one type, create the type first, then grant its own permissions (' . sprintf($grant, 'TYPE') . ').'
        : sprintf(' For content of one type, grant that type\'s own permissions instead, for example: ' . $grant . ' (content types here: %2$s).', $types[0], implode(', ', $types));
    }
    return $hint;
  }

  /**
   * The real permission names an unknown one may mean, as a way on.
   *
   * A model guesses a name from a task's words, which are often the title
   * ("use contextual links" for access contextual links). Names and titles
   * are both looked at; the answer gives names, since a grant takes those.
   *
   * @param string[] $invalid
   *   The names that do not exist.
   * @param array $allPermissions
   *   The site's permissions, by name.
   */
  private function meant(array $invalid, array $allPermissions): string {
    // A title can be shared: each title gives every name that has it.
    $titles = [];
    foreach ($allPermissions as $name => $permission) {
      $titles[trim(strip_tags((string) ($permission['title'] ?? '')))][] = (string) $name;
    }
    $names = array_map('strval', array_keys($allPermissions));
    $meant = [];
    foreach ($invalid as $unknown) {
      foreach (ToolNameSuggester::closest($unknown, $names) as $name) {
        $meant[$name] = $name;
      }
      foreach (ToolNameSuggester::closest($unknown, array_map('strval', array_keys($titles))) as $title) {
        foreach ($titles[$title] as $name) {
          $meant[$name] = $name;
        }
      }
    }
    return $meant === []
      ? 'Find the names with mcp_tools_get_permissions (search for a word of the title).'
      : 'Did you mean: ' . implode(', ', array_slice(array_values($meant), 0, 5)) . '?';
  }

}
