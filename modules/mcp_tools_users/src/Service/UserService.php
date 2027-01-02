<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_users\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\ControlledAccounts;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\EntityReferences;
use Drupal\mcp_tools\Service\FieldValue;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AdminRoles;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\OwnRoles;
use Drupal\mcp_tools\Service\PowerfulRoles;
use Drupal\user\UserInterface;

/**
 * Service for user management operations.
 */
class UserService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PasswordGeneratorInterface $passwordGenerator,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ?AccountInterface $currentUser = NULL,
  ) {}

  /**
   * Create a new user.
   *
   * @param string $username
   *   The username for the new user.
   * @param string $email
   *   The email address for the new user.
   * @param array $options
   *   Optional settings: password, roles, status.
   *
   * @return array
   *   Result array with success status and user data or error.
   */
  public function createUser(string $username, string $email, array $options = []): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }
    if (($denied = EntityAccess::createDenied('user')) !== NULL) {
      return $denied;
    }

    // Validate input lengths to prevent abuse.
    if (strlen($username) > 60) {
      return ['success' => FALSE, 'error' => 'Username cannot exceed 60 characters.'];
    }
    if (strlen($email) > 254) {
      return ['success' => FALSE, 'error' => 'Email cannot exceed 254 characters.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
      return ['success' => FALSE, 'error' => 'Invalid email format.'];
    }

    if (($wrong = self::notRoleNames($options['roles'] ?? [])) !== NULL) {
      return $wrong;
    }

    if (($unknown = $this->unknownRoles($options['roles'] ?? [])) !== NULL) {
      return $unknown;
    }

    if (array_key_exists('status', $options) && ($options['status'] = FieldValue::yesOrNo($options['status'])) === NULL) {
      return self::notYesOrNo();
    }

    // Check if username already exists.
    $existingUser = $this->entityTypeManager->getStorage('user')->loadByProperties(['name' => $username]);
    if (!empty($existingUser)) {
      return ['success' => FALSE, 'error' => 'Unable to create user. Username may already exist or be invalid.'];
    }

    // Check if email already exists.
    $existingEmail = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $email]);
    if (!empty($existingEmail)) {
      return ['success' => FALSE, 'error' => 'Unable to create user. Email may already be in use or be invalid.'];
    }

    // Not an account above the connection: it may choose the password, and
    // it chooses the address. So the account counts as the connection's own.
    $raising = empty($options['roles']) ? [] : OwnRoles::raising($this->entityTypeManager, $this->currentUser, (int) $this->currentUser?->id(), $this->filterRoles($options['roles']));
    if ($raising !== []) {
      return [
        'success' => FALSE,
        'error' => 'A connection does not make an account with more permissions than its own user has: ' . implode(', ', $raising) . '. Leave these roles out, and a person can assign them. No user was made.',
      ];
    }

    try {
      // Generate password if not provided.
      $password = $options['password'] ?? $this->passwordGenerator->generate(16);
      $passwordGenerated = !isset($options['password']);

      $userData = [
        'name' => $username,
        'mail' => $email,
        'pass' => $password,
        'status' => $options['status'] ?? 1,
      ];

      $user = $this->entityTypeManager->getStorage('user')->create($userData);

      // Assign roles if provided (filter out 'administrator').
      if (!empty($options['roles'])) {
        $roles = $this->filterRoles($options['roles']);
        foreach ($roles as $role) {
          $user->addRole($role);
        }
      }

      $user->save();
      ControlledAccounts::add((int) $user->id());

      $this->auditLogger->logSuccess('create_user', 'user', (string) $user->id(), [
        'username' => $username,
        'email' => $email,
        'roles' => $options['roles'] ?? [],
      ]);

      $result = [
        'success' => TRUE,
        'data' => [
          'uid' => $user->id(),
          'uuid' => $user->uuid(),
          'username' => $username,
          'email' => $email,
          'status' => $user->isActive() ? 'active' : 'blocked',
          'roles' => $user->getRoles(TRUE),
          'message' => "User '$username' created successfully.",
        ],
      ];

      // A password made up here is not given back: a model's answer goes
      // into transcripts and logs. (It was returned, and only the tool's
      // outputs kept it from the client, by chance.)
      if ($passwordGenerated) {
        $result['data']['message'] .= ' A random password was set and is not shown. The person sets their own with "Forgot your password?" on the login page, or an administrator sets one.';
      }

      return $result;
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_user', 'user', 'new', ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to create user: ' . $e->getMessage()];
    }
  }

  /**
   * Update an existing user.
   *
   * @param int $uid
   *   The user ID to update.
   * @param array $updates
   *   Array of updates: email, status, roles.
   *
   * @return array
   *   Result array with success status and updated data or error.
   */
  public function updateUser(int $uid, array $updates): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Protect uid 1 (super admin).
    if ($uid === 1) {
      return ['success' => FALSE, 'error' => 'Cannot modify the super admin user (uid 1).'];
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if ($user && ($denied = EntityAccess::denied($user, 'update')) !== NULL) {
      return $denied;
    }
    if (!$user) {
      return [
        'success' => FALSE,
        'error' => "User with ID $uid not found."
          . " Use mcp_tools_get_users to find users.",
      ];
    }

    // Protect users with administrator role. A new e-mail address and a
    // password reset is that account, and a status or a role taken away
    // locks its owner out.
    if ($this->userHasAdminRole($user)) {
      return ['success' => FALSE, 'error' => 'Cannot modify users with administrator privileges via MCP.'];
    }

    // The e-mail address is "mail" in Drupal and "email" in this tool's
    // early versions: both are taken. Anything else is refused, so a change
    // that cannot be made is not reported as made.
    if (isset($updates['mail']) && !isset($updates['email'])) {
      $updates['email'] = $updates['mail'];
    }
    unset($updates['mail']);
    if (array_key_exists('roles', $updates) && ($wrong = self::notRoleNames($updates['roles'])) !== NULL) {
      return $wrong;
    }
    if (array_key_exists('status', $updates) && ($updates['status'] = FieldValue::yesOrNo($updates['status'])) === NULL) {
      return self::notYesOrNo();
    }
    if (isset($updates['email']) && !is_string($updates['email'])) {
      return [
        'success' => FALSE,
        'error' => 'The e-mail address is text. Nothing was changed.',
        'code' => 'INVALID_INPUT',
      ];
    }
    // The account's own fields, by name or without "field_". Base fields
    // (name, pass and the rest) stay out of reach: mail, status and roles
    // have their own checks above and below.
    $own = array_filter($user->getFieldDefinitions(), static fn($definition): bool => !$definition->getFieldStorageDefinition()->isBaseField());
    $fields = [];
    $unknown = [];
    foreach (array_diff(array_keys($updates), ['email', 'status', 'roles']) as $name) {
      $resolved = FieldValue::fieldName($own, (string) $name);
      if ($resolved === NULL) {
        $unknown[] = $name;
      }
      else {
        $fields[$resolved] = $updates[$name];
      }
    }
    if ($unknown !== []) {
      $names = $own === [] ? '' : ' and the account\'s own fields (' . implode(', ', array_keys($own)) . ')';
      return [
        'success' => FALSE,
        'error' => 'Unknown field(s): ' . implode(', ', $unknown) . ". This tool changes mail, status, roles$names. Nothing was changed.",
      ];
    }
    // The account's own fields, and its status and roles, which core keeps
    // for "administer users" (audit of 1.0.0-beta43).
    $asked = array_merge(array_keys($fields), array_values(array_intersect(['status', 'roles'], array_keys($updates))));
    if ($asked !== [] && ($denied = EntityAccess::fieldsDenied($user, $asked)) !== NULL) {
      return $denied;
    }
    // As for the mail: a field of its own can be a way into an account (a
    // phone for the codes of a second factor), so not for one with
    // permissions this connection's own user lacks (found 2026-11-28).
    if ($fields !== [] && ($above = $this->rolesAbove($user)) !== []) {
      return [
        'success' => FALSE,
        'error' => 'The fields of an account with more permissions than the connection\'s own user are not changed via MCP. Roles: ' . implode(', ', $above) . '. A person can change them. Nothing was changed.',
      ];
    }

    try {
      $changedFields = [];

      // Update email.
      if (isset($updates['email'])) {
        // Check if email is already in use by another user.
        $existingEmail = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $updates['email']]);
        $existingEmail = reset($existingEmail);
        if ($existingEmail && $existingEmail->id() != $uid) {
          return ['success' => FALSE, 'error' => "Email '{$updates['email']}' is already in use."];
        }
        // A new address and a password reset is that account: not for one
        // with permissions this connection's own user lacks.
        $above = $this->rolesAbove($user);
        if ($above !== []) {
          return [
            'success' => FALSE,
            'error' => 'The e-mail address of an account with more permissions than the connection\'s own user is not changed via MCP. Roles: ' . implode(', ', $above) . '. A person can change it. Nothing was changed.',
          ];
        }
        $addressChanged = $updates['email'] !== $user->getEmail();
      }

      // Every check is before the first change: a refused call must not leave
      // a changed account in memory for the next one.
      if (isset($updates['roles'])) {
        $newRoles = $this->filterRoles($updates['roles']);
        $currentRoles = $user->getRoles(TRUE);
        if (($unknown = $this->unknownRoles(array_diff($newRoles, $currentRoles))) !== NULL) {
          return $unknown;
        }

        // Not more permissions for the user this connection runs as.
        // An address changed in this same call makes it such an account.
        $asUid = !empty($addressChanged) ? (int) $this->currentUser?->id() : $uid;
        $raising = OwnRoles::raising($this->entityTypeManager, $this->currentUser, $asUid, array_diff($newRoles, $currentRoles));
        if ($raising !== []) {
          return [
            'success' => FALSE,
            'error' => ucfirst(OwnRoles::why($this->currentUser, $asUid)) . ': ' . implode(', ', $raising) . '. A person can assign these roles. Nothing was changed.',
          ];
        }
      }

      if (isset($updates['email'])) {
        $user->setEmail($updates['email']);
        $changedFields[] = 'email';
      }

      // Update status.
      if (isset($updates['status'])) {
        $updates['status'] ? $user->activate() : $user->block();
        $changedFields[] = 'status';
      }

      // Update roles.
      if (isset($updates['roles'])) {
        // Remove roles not in the new list.
        foreach ($currentRoles as $role) {
          if (!in_array($role, $newRoles)) {
            $user->removeRole($role);
          }
        }

        // Add new roles.
        foreach ($newRoles as $role) {
          if (!in_array($role, $currentRoles)) {
            $user->addRole($role);
          }
        }
        $changedFields[] = 'roles';
      }

      foreach ($fields as $name => $value) {
        $user->set($name, FieldValue::normalize($this->entityTypeManager, $own[$name], $value));
        $changedFields[] = $name;
      }
      if ($fields !== [] && ($problem = EntityReferences::problem($user)) !== NULL) {
        // The account in memory has the refused values: forget it.
        $this->entityTypeManager->getStorage('user')->resetCache([$uid]);
        return ['success' => FALSE, 'error' => $problem];
      }

      $user->save();
      if (!empty($addressChanged)) {
        ControlledAccounts::add($uid);
      }

      $this->auditLogger->logSuccess('update_user', 'user', (string) $uid, ['updates' => $changedFields]);

      return [
        'success' => TRUE,
        'data' => [
          'uid' => $uid,
          'username' => $user->getAccountName(),
          'email' => $user->getEmail(),
          'status' => $user->isActive() ? 'active' : 'blocked',
          'roles' => $user->getRoles(TRUE),
          'changed_fields' => $changedFields,
          'message' => "User updated successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('update_user', 'user', (string) $uid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to update user: ' . $e->getMessage()];
    }
  }

  /**
   * Block a user.
   *
   * @param int $uid
   *   The user ID to block.
   *
   * @return array
   *   Result array with success status or error.
   */
  public function blockUser(int $uid): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Protect uid 1 (super admin).
    if ($uid === 1) {
      return ['success' => FALSE, 'error' => 'Cannot block the super admin user (uid 1).'];
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if ($user && ($denied = EntityAccess::denied($user, 'update')) !== NULL) {
      return $denied;
    }
    // Core keeps the account's status and roles for "administer users":
    // update access alone is a user's own account (audit of 1.0.0-beta43).
    if ($user && ($denied = EntityAccess::fieldsDenied($user, ['status'])) !== NULL) {
      return $denied;
    }
    if (!$user) {
      return [
        'success' => FALSE,
        'error' => "User with ID $uid not found."
          . " Use mcp_tools_get_users to find users.",
      ];
    }

    // Protect users with administrator role.
    if ($this->userHasAdminRole($user)) {
      return ['success' => FALSE, 'error' => 'Cannot block users with administrator privileges via MCP.'];
    }

    if (!$user->isActive()) {
      return [
        'success' => TRUE,
        'data' => [
          'uid' => $uid,
          'username' => $user->getAccountName(),
          'status' => 'blocked',
          'message' => 'User was already blocked.',
          'changed' => FALSE,
        ],
      ];
    }

    try {
      $user->block();
      $user->save();

      $this->auditLogger->logSuccess('block_user', 'user', (string) $uid, [
        'username' => $user->getAccountName(),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'uid' => $uid,
          'username' => $user->getAccountName(),
          'status' => 'blocked',
          'message' => "User '{$user->getAccountName()}' has been blocked.",
          'changed' => TRUE,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('block_user', 'user', (string) $uid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to block user: ' . $e->getMessage()];
    }
  }

  /**
   * Activate a blocked user.
   *
   * @param int $uid
   *   The user ID to activate.
   *
   * @return array
   *   Result array with success status or error.
   */
  public function activateUser(int $uid): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Protect uid 1 (super admin): somebody blocked it on purpose.
    if ($uid === 1) {
      return ['success' => FALSE, 'error' => 'Cannot activate the super admin user (uid 1).'];
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if ($user && ($denied = EntityAccess::denied($user, 'update')) !== NULL) {
      return $denied;
    }
    // Core keeps the account's status and roles for "administer users":
    // update access alone is a user's own account (audit of 1.0.0-beta43).
    if ($user && ($denied = EntityAccess::fieldsDenied($user, ['status'])) !== NULL) {
      return $denied;
    }
    if (!$user) {
      return [
        'success' => FALSE,
        'error' => "User with ID $uid not found."
          . " Use mcp_tools_get_users to find users.",
      ];
    }

    // An administrator that somebody blocked is not switched on again here.
    if (!$user->isActive() && $this->userHasAdminRole($user)) {
      return ['success' => FALSE, 'error' => 'Cannot activate users with administrator privileges via MCP.'];
    }

    if ($user->isActive()) {
      return [
        'success' => TRUE,
        'data' => [
          'uid' => $uid,
          'username' => $user->getAccountName(),
          'status' => 'active',
          'message' => 'User was already active.',
          'changed' => FALSE,
        ],
      ];
    }

    try {
      $user->activate();
      $user->save();

      $this->auditLogger->logSuccess('activate_user', 'user', (string) $uid, [
        'username' => $user->getAccountName(),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'uid' => $uid,
          'username' => $user->getAccountName(),
          'status' => 'active',
          'message' => "User '{$user->getAccountName()}' has been activated.",
          'changed' => TRUE,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('activate_user', 'user', (string) $uid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to activate user: ' . $e->getMessage()];
    }
  }

  /**
   * Assign roles to a user.
   *
   * @param int $uid
   *   The user ID.
   * @param array $roles
   *   Array of role machine names to assign.
   *
   * @return array
   *   Result array with success status or error.
   */
  public function assignRoles(int $uid, array $roles): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    if (($wrong = self::notRoleNames($roles)) !== NULL) {
      return $wrong;
    }

    // As an update of the account: uid 1 and administrators are left alone.
    if ($uid === 1) {
      return ['success' => FALSE, 'error' => 'Cannot modify the super admin user (uid 1).'];
    }

    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if ($user && ($denied = EntityAccess::denied($user, 'update')) !== NULL) {
      return $denied;
    }
    // Core keeps the account's status and roles for "administer users":
    // update access alone is a user's own account (audit of 1.0.0-beta43).
    if ($user && ($denied = EntityAccess::fieldsDenied($user, ['roles'])) !== NULL) {
      return $denied;
    }
    if (!$user) {
      return [
        'success' => FALSE,
        'error' => "User with ID $uid not found."
          . " Use mcp_tools_get_users to find users.",
      ];
    }

    if ($this->userHasAdminRole($user)) {
      return ['success' => FALSE, 'error' => 'Cannot modify users with administrator privileges via MCP.'];
    }

    // Filter out 'administrator' role.
    $filteredRoles = $this->filterRoles($roles);
    $blockedRoles = array_diff($roles, $filteredRoles);
    // And, for the user this connection runs as, a role that would give
    // it a permission it does not have.
    $raisingRoles = OwnRoles::raising($this->entityTypeManager, $this->currentUser, $uid, $filteredRoles);
    $filteredRoles = array_values(array_diff($filteredRoles, $raisingRoles));

    try {
      $addedRoles = [];
      $existingRoles = $user->getRoles(TRUE);

      $unknownRoles = [];
      foreach ($filteredRoles as $role) {
        // Verify role exists.
        $roleEntity = $this->entityTypeManager->getStorage('user_role')->load($role);
        if (!$roleEntity) {
          $unknownRoles[] = $role;
          continue;
        }

        if (!in_array($role, $existingRoles)) {
          $user->addRole($role);
          $addedRoles[] = $role;
        }
      }

      $user->save();

      $this->auditLogger->logSuccess('assign_roles', 'user', (string) $uid, [
        'username' => $user->getAccountName(),
        'added_roles' => $addedRoles,
      ]);

      $result = [
        'success' => TRUE,
        'data' => [
          'uid' => $uid,
          'username' => $user->getAccountName(),
          'roles' => $user->getRoles(TRUE),
          'added_roles' => $addedRoles,
          'message' => empty($addedRoles) ? 'No new roles were added.' : 'Roles assigned successfully.',
        ],
      ];

      // Say what was left out and why, in the message: a field that the
      // tool does not declare never reaches the caller.
      if (!empty($blockedRoles)) {
        $result['data']['blocked_roles'] = $blockedRoles;
        $result['data']['blocked_roles_note'] = 'An administrator role cannot be assigned via MCP.';
        $result['data']['message'] .= ' Not assigned, because an administrator role cannot be assigned via MCP: ' . implode(', ', $blockedRoles) . '.';
      }
      if ($raisingRoles !== []) {
        $result['data']['message'] .= ' Not assigned, because ' . OwnRoles::why($this->currentUser, $uid) . ': ' . implode(', ', $raisingRoles) . '. A person can assign them.';
      }
      if ($unknownRoles !== []) {
        $result['data']['message'] .= ' Not assigned, because there is no such role: ' . implode(', ', $unknownRoles) . '. Use mcp_tools_get_roles to see the roles.';
      }

      return $result;
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('assign_roles', 'user', (string) $uid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to assign roles: ' . $e->getMessage()];
    }
  }

  /**
   * Filter out prohibited roles.
   *
   * SECURITY: This method uses multiple layers of protection:
   * 1. Explicit blocklist of known dangerous role names
   * 2. Pattern matching to catch variations (admin*, *administrator*, super*)
   * 3. Case-insensitive matching to prevent bypass via case variation.
   *
   * @param array $roles
   *   Array of role machine names.
   *
   * @return array
   *   Filtered array of roles with blocked roles removed.
   */
  protected function filterRoles(array $roles): array {
    return array_filter($roles, fn($role): bool => is_string($role) && !AdminRoles::isAdmin($this->entityTypeManager, $role));
  }

  /**
   * The refusal when these are not names of roles, or NULL.
   *
   * Drupal takes {"target_id": "administrator"} for a role as well. Cast to
   * text for the check it was "Array", no administrator role, and the
   * account got the role with nobody asked (review before 1.0.0-beta55).
   *
   * @param mixed $roles
   *   The roles of the call.
   */
  private static function notRoleNames(mixed $roles): ?array {
    if (is_array($roles) && array_filter($roles, 'is_string') === $roles) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => 'Give the roles as a list of machine names, like ["editor"]. mcp_tools_get_roles lists them. Nothing was changed.',
      'code' => 'INVALID_INPUT',
    ];
  }

  /**
   * The refusal when one of these roles does not exist, or NULL.
   *
   * Drupal saves the name all the same, and the account has the role from
   * the day one is made with that name: with nobody asked, whatever it may
   * do (review before 1.0.0-beta55). An administrator role is left out
   * before this, and its name is not told apart here.
   *
   * @param string[] $roles
   *   The roles the call would give.
   */
  private function unknownRoles(array $roles): ?array {
    $roles = $this->filterRoles($roles);
    $unknown = $roles === [] ? [] : array_diff($roles, array_keys($this->entityTypeManager->getStorage('user_role')->loadMultiple($roles)));
    if ($unknown === []) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => 'There is no such role: ' . implode(', ', $unknown) . '. mcp_tools_get_roles lists them. Nothing was changed.',
      'code' => 'INVALID_INPUT',
    ];
  }

  /**
   * Check if a role is blocked from MCP assignment.
   *
   * @param string $role
   *   The role machine name.
   *
   * @return bool
   *   TRUE if the role is blocked.
   */
  public function isRoleBlocked(string $role): bool {
    $filtered = $this->filterRoles([$role]);
    return empty($filtered);
  }

  /**
   * Why a person is asked before an account gets these roles, or NULL.
   *
   * Only for the roles the call would give: not those the account has, nor
   * those the service refuses.
   *
   * @param int|null $uid
   *   The account, or NULL for one the call makes.
   * @param mixed $roles
   *   The roles of the call.
   * @param string $username
   *   The name of an account the call makes.
   */
  public function whyAskForRoles(?int $uid, mixed $roles, string $username = ''): ?string {
    if (!is_array($roles)) {
      return NULL;
    }
    $roles = $this->filterRoles($roles);
    // An account this user may not make is refused, so nobody is asked.
    if ($uid === NULL && EntityAccess::createDenied('user') !== NULL) {
      return NULL;
    }
    if ($uid !== NULL) {
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if (!$user instanceof UserInterface || $uid === 1 || $this->userHasAdminRole($user) || EntityAccess::denied($user, 'update') !== NULL || EntityAccess::fieldsDenied($user, ['roles']) !== NULL) {
        return NULL;
      }
      $roles = array_diff($roles, $user->getRoles(TRUE));
      $username = $user->getAccountName();
    }
    $roles = array_diff($roles, OwnRoles::raising($this->entityTypeManager, $this->currentUser, $uid ?? (int) $this->currentUser?->id(), $roles));
    return PowerfulRoles::question($this->entityTypeManager, $roles, sprintf('The %saccount %s', $uid === NULL ? 'new ' : '', PowerfulRoles::quoted($username)));
  }

  /**
   * The roles of an account that are above the connection's own user.
   */
  protected function rolesAbove(UserInterface $user): array {
    return OwnRoles::raising($this->entityTypeManager, $this->currentUser, (int) $this->currentUser?->id(), $user->getRoles(TRUE));
  }

  /**
   * Check if a user has administrator-level privileges.
   *
   * SECURITY: Users with admin roles cannot be blocked/deleted via MCP
   * to prevent lockout attacks.
   *
   * @param \Drupal\user\UserInterface $user
   *   The user entity.
   *
   * @return bool
   *   TRUE if the user has administrator privileges.
   */
  protected function userHasAdminRole($user): bool {
    $roles = $user->getRoles(TRUE);
    foreach ($roles as $role) {
      if ($this->isRoleBlocked($role)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The refusal of a status that is neither yes nor no.
   *
   * PHP reads any text as true, "blocked" too, so a cast would activate the
   * account.
   */
  private static function notYesOrNo(): array {
    return [
      'success' => FALSE,
      'error' => 'The status is true (active) or false (blocked). Nothing was changed.',
      'code' => 'INVALID_INPUT',
    ];
  }

}
