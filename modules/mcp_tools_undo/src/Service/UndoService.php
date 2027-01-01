<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_undo\Service;

use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\mcp_tools\Service\OwnRoles;
use Drupal\mcp_tools\Service\PowerfulRoles;
use Drupal\mcp_tools\Service\StoredValues;
use Drupal\mcp_tools_structure\Service\RoleService;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Service\AdminRoles;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\McpToolCallContext;

/**
 * Undoes what one tool call changed, when nothing changed since.
 *
 * Each change is checked first: an entity or config that is not as the
 * call left it refuses the whole undo, so later work is not overwritten.
 * Then the changes are undone newest first: what the call made is deleted,
 * what it changed gets the revision or the values before, what it deleted
 * is made again. Drupal's own APIs do each, so a config entity's side
 * effects (a field's table, a content type's settings) happen as on a
 * save by hand.
 */
class UndoService {

  public function __construct(
    protected ChangeJournal $journal,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected ConfigManagerInterface $configManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected AccountInterface $currentUser,
    protected McpToolCallContext $toolCallContext,
    protected ?RoleService $roleService = NULL,
  ) {}

  /**
   * The newest calls that changed something, and what they changed.
   */
  public function recent(int $limit = 20): array {
    $calls = [];
    foreach ($this->journal->recent($limit) as $callId) {
      $record = $this->journal->get($callId);
      $calls[] = [
        'call_id' => $callId,
        'time' => date('c', (int) $record['time']),
        'uid' => $record['uid'],
        'undone' => isset($record['undone_by']),
        'changes' => array_map(fn(array $change): array => $this->describe($change, $this->mayName($change, $record)), $record['changes']),
      ];
    }
    return [
      'success' => TRUE,
      'data' => [
        'calls' => $calls,
        'message' => $calls ? sprintf('%d recent calls changed something. mcp_undo_call undoes one.', count($calls)) : 'No tool call has changed anything that is kept.',
      ],
    ];
  }

  /**
   * Undoes one call.
   *
   * @param string $callId
   *   The call.
   * @param bool $byPerson
   *   TRUE from the Reports page: the route checked the person's Drupal
   *   permission, so the scopes of an MCP connection do not apply.
   */
  public function undo(string $callId, bool $byPerson = FALSE): array {
    $record = $this->journal->get($callId);
    if ($record === NULL) {
      return [
        'success' => FALSE,
        'error' => "No changes are kept for the call '$callId'. mcp_undo_recent lists the recent calls.",
        'code' => 'NOT_FOUND',
      ];
    }
    if (isset($record['undone_by'])) {
      return ['success' => FALSE, 'error' => "The call '$callId' was undone already.", 'code' => 'ALREADY_UNDONE'];
    }
    if (($extensions = $this->extensionsChanged($record['changes'])) !== []) {
      return [
        'success' => FALSE,
        'error' => sprintf("Nothing was undone: the call %s enabled or uninstalled %s. Undo does not change the list of modules and themes: written back, a module drops off the list with its tables and config left, and the site can break. Uninstalling a module is for the Extend page (drush pm:uninstall), and it deletes what the module stored; a theme, for the Appearance page.", $callId, implode(', ', $extensions)),
        'code' => 'NOT_UNDOABLE',
      ];
    }
    // Drupal's access for each change, as on the site (EntityAccess): an
    // undo deletes what a call made, makes again what it deleted, and puts
    // back what it changed. Undoing one's own "made" deleted it whoever may
    // delete it. All asked first, before a limit is counted or anything is
    // put back.
    foreach (array_reverse($record['changes']) as $change) {
      if (($denied = $this->deniedChange($change, $byPerson)) !== NULL) {
        $denied['error'] = 'Nothing was undone. ' . $denied['error'];
        return $denied;
      }
    }

    // Another account's call needs the admin scope.
    $mine = (int) $record['uid'] === (int) $this->currentUser->id();
    $allowed = $byPerson || ($mine ? $this->accessManager->canWrite('write', count($record['changes'])) : $this->accessManager->canAdmin('structure', count($record['changes'])));
    if (!$allowed) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Config-only mode holds for what an undo writes.
    foreach ($byPerson ? [] : $record['changes'] as $change) {
      $kind = $change['kind'] === 'config' ? AccessManager::WRITE_KIND_CONFIG : AccessManager::WRITE_KIND_CONTENT;
      if (!$this->accessManager->isWriteKindAllowed($kind)) {
        return [
          'success' => FALSE,
          'error' => "Nothing was undone: the call changed $kind, and config-only mode does not allow that.",
          'code' => 'ACCESS_DENIED',
        ];
      }
      // Config the call made is deleted, and the content made of it since
      // with it.
      $made = $change['kind'] === 'config' && $change['op'] === 'made' ? $this->configManager->loadConfigEntityByName($change['name']) : NULL;
      if ($made instanceof ConfigEntityInterface && ($refusal = ContentAtStake::refusal($this->accessManager, ContentAtStake::count($this->entityTypeManager, $made), "content items of {$change['name']}")) !== NULL) {
        $refusal['error'] = 'Nothing was undone. ' . $refusal['error'];
        return $refusal;
      }
    }

    $changes = array_reverse($record['changes']);
    $conflicts = [];
    foreach ($changes as $change) {
      if (($why = $this->conflict($change)) !== NULL) {
        $conflicts[] = $this->describe($change) + ['why' => $why];
      }
    }
    if ($conflicts) {
      return [
        'success' => FALSE,
        'error' => sprintf('Nothing was undone: %d of the call\'s changes were changed again since, and undoing them would overwrite that. %s', count($conflicts), implode(' ', array_column($conflicts, 'why'))),
        'code' => 'CONFLICT',
        'conflicts' => $conflicts,
      ];
    }

    $done = [];
    foreach ($changes as $change) {
      try {
        $change['kind'] === 'entity' ? $this->undoEntity($change, $callId) : $this->undoConfig($change);
      }
      catch (\Throwable $e) {
        // What was put back before it stays put back: say which.
        $this->auditLogger->logFailure('undo_call', 'mcp_call', $callId, [
          'changes' => count($changes),
          'undone' => array_map(static fn(array $one): string => implode(' ', array_filter(array_map('strval', array_filter($one, 'is_scalar')))), $done),
          'error' => $e->getMessage(),
        ]);
        return [
          'success' => FALSE,
          'error' => sprintf('The undo stopped halfway: %d of the %d changes were put back, and the next one failed: %s A person looks at what is left; asked again, the undo finds the first ones changed and does nothing.', count($done), count($changes), rtrim($e->getMessage(), '.') . '.'),
          'code' => 'EXECUTION_FAILED',
          'undone_count' => count($done),
          'undone' => $done,
        ];
      }
      $done[] = $this->describe($change);
    }
    $this->journal->markUndone($callId, $byPerson ? 'a person' : (string) ($this->toolCallContext->getCorrelationId() ?? 'direct'));
    $this->auditLogger->logSuccess('undo_call', 'mcp_call', $callId, ['changes' => count($done)]);
    return [
      'success' => TRUE,
      'data' => [
        'call_id' => $callId,
        'undone_count' => count($done),
        'undone' => $done,
        'message' => sprintf('Undone: %d changes of the call %s.', count($done), $callId),
      ],
    ];
  }

  /**
   * The modules and themes a call enabled or uninstalled.
   *
   * By the list in core.extension as the call found it and as it is now.
   * A recipe can enable modules, and mcp_config_enable_module does.
   *
   * @param array<int, array<string, mixed>> $changes
   *   The call's changes.
   *
   * @return string[]
   *   Their names; none when the call changed neither list.
   */
  protected function extensionsChanged(array $changes): array {
    foreach ($changes as $change) {
      if ($change['kind'] !== 'config' || $change['name'] !== 'core.extension') {
        continue;
      }
      $before = (array) ($change['data_before'] ?? []);
      $now = (array) $this->configFactory->get('core.extension')->getRawData();
      $names = [];
      foreach (['module', 'theme'] as $list) {
        $was = array_keys((array) ($before[$list] ?? []));
        $is = array_keys((array) ($now[$list] ?? []));
        $names = array_merge($names, array_diff($is, $was), array_diff($was, $is));
      }
      return array_values(array_unique($names));
    }
    return [];
  }

  /**
   * Why a change cannot be undone now, or NULL.
   */
  protected function conflict(array $change): ?string {
    if ($change['kind'] === 'config') {
      $config = $this->configFactory->get($change['name']);
      if ($change['op'] === 'deleted') {
        return $config->isNew() ? NULL : "The config {$change['name']} was made again since.";
      }
      if ($config->isNew()) {
        return $change['op'] === 'made' ? NULL : "The config {$change['name']} was deleted since.";
      }
      return ChangeJournal::hash($config->getRawData()) === $change['after'] ? NULL : "The config {$change['name']} was changed since.";
    }
    $storage = $this->entityTypeManager->getStorage($change['entity_type']);
    $storage->resetCache([$change['id']]);
    $entity = $storage->load($change['id']);
    $what = "{$change['entity_type']} {$change['id']}";
    if ($change['op'] === 'deleted') {
      return $entity === NULL ? NULL : "The $what was made again since.";
    }
    if (!$entity instanceof ContentEntityInterface) {
      return $change['op'] === 'made' ? NULL : "The $what was deleted since.";
    }
    $now = ChangeJournal::stamp($entity);
    $after = $change['after'];
    // The call's revision may be a draft that waits: then it is the newest
    // one, not the live one that load() gives.
    if (isset($after['revision']) && $now['revision'] !== $after['revision'] && $storage instanceof RevisionableStorageInterface
      && (string) $storage->getLatestRevisionId($entity->id()) === $after['revision']) {
      $now['revision'] = $after['revision'];
    }
    $same = isset($after['revision']) ? $now['revision'] === $after['revision']
      : (isset($after['changed']) ? $now['changed'] === $after['changed'] : $now['hash'] === $after['hash']);
    return $same ? NULL : "The $what was changed since.";
  }

  /**
   * The refusal for one change the user may not undo, or NULL.
   *
   * @param array<string, mixed> $change
   *   One change of the call, as the journal keeps it.
   * @param bool $byPerson
   *   Whether a person undoes it on the site.
   */
  protected function deniedChange(array $change, bool $byPerson = FALSE): ?array {
    // The rules the role and user tools hold to, whether or not Drupal's
    // access is asked here: for an undo a tool asks for. A person who
    // undoes on the site is held to Drupal's own access, as anywhere there
    // (review of the audit fixes).
    if (!$byPerson && ($refusal = $this->grantRefusal($change)) !== NULL) {
      return $refusal;
    }
    if (!EntityAccess::applies()) {
      return NULL;
    }
    if ($change['kind'] === 'entity') {
      return $this->deniedEntityChange($change);
    }
    $name = (string) $change['name'];
    $entityTypeId = $this->configManager->getEntityTypeIdByName($name);
    if ($entityTypeId === NULL) {
      return $this->deniedSetting($name, (array) ($change['data_before'] ?? []));
    }
    $entity = $this->configManager->loadConfigEntityByName($name);
    if ($change['op'] !== 'deleted' && $entity !== NULL) {
      return EntityAccess::denied($entity, $change['op'] === 'made' ? 'delete' : 'update');
    }
    // Made again from what it was. Some config has no create access of its
    // own (no admin permission): a field and a display ask what Field UI
    // asks for them.
    $data = (array) ($change['data_before'] ?? []);
    $target = (string) ($data['entity_type'] ?? $data['targetEntityType'] ?? '');
    return match ($entityTypeId) {
      'field_config', 'field_storage_config', 'base_field_override' => EntityAccess::permissionDenied("administer $target fields", "put back the field $name"),
      'entity_view_display' => EntityAccess::permissionDenied("administer $target display", "put back the display $name"),
      'entity_form_display' => EntityAccess::permissionDenied("administer $target form display", "put back the form display $name"),
      default => $this->entityTypeManager->getDefinition($entityTypeId)->getAdminPermission()
        ? EntityAccess::createDenied($entityTypeId)
        : EntityAccess::permissionDenied('administer site configuration', "put back $name"),
    };
  }

  /**
   * Which powerful roles an undo gives back, for the person asked.
   *
   * Giving an account such a role asks by name, and an undo of its removal
   * asked about "every change" (review before 1.0.0-beta55).
   */
  public function whyAskForRoles(string $callId): string {
    $record = $this->journal->get($callId);
    $said = [];
    foreach ($record['changes'] ?? [] as $change) {
      if (($roles = $this->rolesComing($change)) !== [] && $this->mayName($change, $record)) {
        $said[] = PowerfulRoles::question($this->entityTypeManager, $roles, 'The account with the ID ' . (int) $change['id']);
      }
    }
    return implode(' ', array_filter($said));
  }

  /**
   * The roles an account gets back when this change is undone.
   *
   * @param array<string, mixed> $change
   *   One change of the call, as the journal keeps it.
   *
   * @return string[]
   *   The roles it had before the change and has not now.
   */
  protected function rolesComing(array $change): array {
    if ($change['kind'] !== 'entity' || ($change['entity_type'] ?? '') !== 'user' || $change['op'] === 'made' || !isset($change['values_before']['roles'])) {
      return [];
    }
    $entity = $change['op'] === 'deleted' ? NULL : $this->entityTypeManager->getStorage('user')->load($change['id']);
    $now = $entity === NULL ? [] : $entity->getRoles(TRUE);
    $before = array_column((array) $change['values_before']['roles'], 'target_id');
    return array_values(array_diff(array_map('strval', $before), array_map('strval', $now)));
  }

  /**
   * The refusal for permissions or roles coming back, or NULL.
   *
   * A role's permissions and a user's roles come back only as the tools
   * give them: not the ones never given, not unsafe ones to every visitor,
   * not a raise of the connection's own account (audit of beta43).
   *
   * @param array<string, mixed> $change
   *   One change of the call, as the journal keeps it.
   */
  protected function grantRefusal(array $change): ?array {
    if ($change['kind'] !== 'entity') {
      $name = (string) $change['name'];
      if ($change['op'] === 'made' || $this->configManager->getEntityTypeIdByName($name) !== 'user_role') {
        return NULL;
      }
      return $this->roleRefusal($change, $this->configManager->loadConfigEntityByName($name));
    }
    if ($change['entity_type'] !== 'user' || $change['op'] === 'made' || !isset($change['values_before']['roles'])) {
      return NULL;
    }
    $coming = $this->rolesComing($change);
    // An administrator role is never given, to whomever (AdminRoles).
    $admin = array_filter($coming, fn(string $role): bool => AdminRoles::isAdmin($this->entityTypeManager, $role));
    if ($admin === [] && ($coming === [] || OwnRoles::raising($this->entityTypeManager, $this->currentUser, (int) $change['id'], $coming) === [])) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => 'Nothing was undone. It would give back ' . ($admin !== [] ? 'an administrator role' : 'roles that raise the account of this connection') . ': ' . implode(', ', $admin ?: $coming) . '. A person does that on the site.',
      'code' => 'ACCESS_DENIED',
    ];
  }

  /**
   * The refusal for a role's permissions coming back, or NULL.
   *
   * @param array<string, mixed> $change
   *   The change of the role's config.
   * @param object|null $role
   *   The role as it is now, if it is there.
   */
  protected function roleRefusal(array $change, ?object $role): ?array {
    $before = array_map('strval', (array) (($change['data_before'] ?? [])['permissions'] ?? []));
    $now = $role !== NULL && method_exists($role, 'getPermissions') ? $role->getPermissions() : [];
    $coming = array_values(array_diff($before, $now));
    if ($coming === []) {
      return NULL;
    }
    // Without the structure tools no tool gives a permission, and an undo
    // does not either.
    $why = $this->roleService === NULL
      ? 'It would give back permissions (' . implode(', ', $coming) . '), which a person does on the site.'
      : $this->roleService->refusalToGrant($coming, (string) (($change['data_before'] ?? [])['id'] ?? ''));
    if ($why === NULL) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => 'Nothing was undone. ' . $why,
      'code' => 'ACCESS_DENIED',
    ];
  }

  /**
   * The refusal for one change of content the user may not undo, or NULL.
   *
   * What was made is deleted: delete access. What was deleted is made
   * again as it was: create access, and the access to set each field it
   * had (its owner, its status, its dates). What was changed is put back:
   * update access, the access to set each field that changes back, and for
   * a node going back to a revision "revert revision", as the revision tool
   * asks.
   *
   * @param array<string, mixed> $change
   *   One change of content, as the journal keeps it.
   */
  protected function deniedEntityChange(array $change): ?array {
    if (!$this->entityTypeManager->hasDefinition($change['entity_type'])) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage($change['entity_type']);
    $type = $storage->getEntityType();
    $own = array_filter([
      $type->getKey('id'),
      $type->getKey('uuid'),
      $type->getKey('revision'),
      $type->getKey('bundle'),
      $type->getKey('langcode'),
      'default_langcode',
      'changed',
    ]);
    if ($change['op'] === 'deleted') {
      $bundleKey = (string) $type->getKey('bundle');
      $bundle = $bundleKey === '' ? NULL : ($change['values_before'][$bundleKey][0]['target_id'] ?? $change['values_before'][$bundleKey][0]['value'] ?? NULL);
      if (($denied = EntityAccess::createDenied($change['entity_type'], is_string($bundle) ? $bundle : NULL)) !== NULL) {
        return $denied;
      }
      $probe = $storage->create($bundleKey !== '' && is_string($bundle) ? [$bundleKey => $bundle] : []);
      $fields = array_diff(array_keys((array) $change['values_before']), $own);
      return EntityAccess::fieldsDenied($probe, array_values(array_filter($fields, static fn($f) => !str_starts_with((string) $f, 'revision_'))));
    }
    $entity = $storage->load($change['id']);
    if ($entity === NULL) {
      return NULL;
    }
    if ($change['op'] === 'made') {
      return EntityAccess::denied($entity, 'delete');
    }
    if (($denied = EntityAccess::denied($entity, 'update')) !== NULL) {
      return $denied;
    }
    if (isset($change['revision_before']) && $change['entity_type'] === 'node' && ($before = $storage->loadRevision($change['revision_before'])) !== NULL
      && ($denied = EntityAccess::denied($before, 'revert revision')) !== NULL) {
      return $denied;
    }
    // The fields that change back: the ones the change recorded.
    $back = [];
    foreach ((array) ($change['values_before'] ?? []) as $field => $items) {
      if (!in_array($field, $own, TRUE) && !str_starts_with((string) $field, 'revision_') && $entity->hasField($field) && $entity->get($field)->getValue() != $items) {
        $back[] = $field;
      }
    }
    return EntityAccess::fieldsDenied($entity, $back);
  }

  /**
   * The refusal for a plain setting the user may not put back, or NULL.
   *
   * The permission the setting's own page asks: themes and their settings
   * "administer themes", the module list "administer modules" (and themes
   * for its themes), the sitemap's "administer sitemap settings", the
   * account settings "administer account settings", the rest "administer
   * site configuration".
   *
   * @param string $name
   *   The setting's config name.
   * @param array<string, mixed> $before
   *   What the setting was.
   */
  protected function deniedSetting(string $name, array $before): ?array {
    $doing = "put back the setting $name";
    if ($name === 'core.extension') {
      $now = $this->configFactory->get($name)->getRawData();
      if (($now['module'] ?? []) != ($before['module'] ?? []) && ($denied = EntityAccess::permissionDenied('administer modules', $doing)) !== NULL) {
        return $denied;
      }
      return ($now['theme'] ?? []) != ($before['theme'] ?? []) ? EntityAccess::permissionDenied('administer themes', $doing) : NULL;
    }
    $themes = array_keys((array) $this->configFactory->get('core.extension')->get('theme'));
    $prefix = explode('.', $name)[0];
    $permission = match (TRUE) {
      $name === 'system.theme' || $name === 'system.theme.global' || ($name === "$prefix.settings" && in_array($prefix, $themes, TRUE)) => 'administer themes',
      $prefix === 'simple_sitemap' => 'administer sitemap settings',
      $name === 'user.settings' || $name === 'user.mail' => 'administer account settings',
      default => 'administer site configuration',
    };
    return EntityAccess::permissionDenied($permission, $doing);
  }

  /**
   * Undoes a change to a content entity.
   */
  protected function undoEntity(array $change, string $callId): void {
    $storage = $this->entityTypeManager->getStorage($change['entity_type']);
    $entity = $storage->load($change['id']);
    switch ($change['op']) {
      case 'made':
        $entity?->delete();
        return;

      case 'deleted':
        $made = $storage->create($change['values_before']);
        $made->enforceIsNew();
        // Every language it had: language and default flags are the
        // translation's own, set by addTranslation().
        foreach ($change['translations_before'] ?? [] as $langcode => $values) {
          if ($made instanceof ContentEntityInterface && !$made->hasTranslation($langcode)) {
            $made->addTranslation($langcode, array_diff_key($values, array_flip(['langcode', 'default_langcode'])));
          }
        }
        StoredValues::keep($made);
        $made->save();
        return;
    }
    if (isset($change['revision_before'])) {
      // Back to the revision before, as a new revision: the history stays.
      // In the language of the change: createRevision() takes that one from
      // the revision before and the others from what is live, so an undo of
      // a French edit puts French back and nothing else. And as what the
      // revision before was: a draft that waited waits again, what was live
      // is live again.
      $before = $storage->loadRevision($change['revision_before']);
      $langcode = (string) ($change['langcode'] ?? '');
      if ($langcode !== '' && $before instanceof ContentEntityInterface && $before->hasTranslation($langcode)) {
        $before = $before->getTranslation($langcode);
      }
      // A call that made a waiting draft live: what was live before is live
      // again, then the draft waits again on top of it.
      if (isset($change['live_before']) && ($live = $storage->loadRevision($change['live_before'])) instanceof ContentEntityInterface) {
        if ($langcode !== '' && $live->hasTranslation($langcode)) {
          $live = $live->getTranslation($langcode);
        }
        $back = $storage->createRevision($live, TRUE);
        if ($back instanceof RevisionLogInterface) {
          $back->setRevisionLogMessage("Undo of the MCP Tools call $callId");
        }
        StoredValues::keep($back);
        $back->save();
        $storage->resetCache([$entity->id()]);
      }
      $revert = $storage->createRevision($before, !isset($change['live_before']) && ($before->isDefaultRevision() || $before->wasDefaultRevision()));
      if ($revert instanceof RevisionLogInterface) {
        $revert->setRevisionLogMessage("Undo of the MCP Tools call $callId");
      }
      StoredValues::keep($revert);
      $revert->save();
      return;
    }
    $keys = $entity->getEntityType()->getKeys();
    $never = array_filter([$keys['id'] ?? NULL, $keys['uuid'] ?? NULL, $keys['revision'] ?? NULL, 'changed']);
    foreach ($change['values_before'] as $field => $items) {
      if (in_array($field, $never, TRUE) || !$entity->hasField($field) || $entity->get($field)->getValue() == $items) {
        continue;
      }
      $entity->set($field, $items);
      // A password comes back as the hash it was, not hashed again.
      if ($field === 'pass' && isset($entity->get('pass')->pre_hashed)) {
        $entity->get('pass')->pre_hashed = TRUE;
      }
    }
    // The other languages: what the save changed or took away comes back,
    // what it added goes.
    $skip = array_flip(array_merge($never, ['langcode', 'default_langcode']));
    foreach ($change['translations_before'] ?? [] as $langcode => $values) {
      $values = array_diff_key($values, $skip);
      if (!$entity->hasTranslation($langcode)) {
        $entity->addTranslation($langcode, $values);
        continue;
      }
      $translation = $entity->getTranslation($langcode);
      foreach ($values as $field => $items) {
        if ($translation->hasField($field) && $translation->get($field)->getValue() != $items) {
          $translation->set($field, $items);
        }
      }
    }
    foreach ($change['translations_added'] ?? [] as $langcode) {
      if ($entity->hasTranslation($langcode) && $entity->getUntranslated()->language()->getId() !== $langcode) {
        $entity->removeTranslation($langcode);
      }
    }
    StoredValues::keep($entity);
    $entity->save();
  }

  /**
   * Undoes a change to config, through the config entity when it is one.
   */
  protected function undoConfig(array $change): void {
    $name = $change['name'];
    $entityTypeId = $this->configManager->getEntityTypeIdByName($name);
    if ($entityTypeId !== NULL) {
      $storage = $this->entityTypeManager->getStorage($entityTypeId);
      $entity = $this->configManager->loadConfigEntityByName($name);
      if ($change['op'] === 'made') {
        $entity?->delete();
      }
      elseif ($storage instanceof ConfigEntityStorageInterface) {
        $entity = $change['op'] === 'deleted' || $entity === NULL
          ? $storage->createFromStorageRecord($change['data_before'])
          : $storage->updateFromStorageRecord($entity, $change['data_before']);
        $entity->save();
      }
      return;
    }
    $config = $this->configFactory->getEditable($name);
    $change['op'] === 'made' ? $config->delete() : $config->setData($change['data_before'])->save();
  }

  /**
   * Whether the list may name the content of a change to this user.
   *
   * One's own call, whoever may see the list under Reports, or who may view
   * the content: the list gave the titles of others' unpublished content
   * (audit before 1.0.0).
   */
  private function mayName(array $change, array $record): bool {
    if (!EntityAccess::applies() || (int) $record['uid'] === (int) $this->currentUser->id() || $this->currentUser->hasPermission('view mcp tool calls')) {
      return TRUE;
    }
    // Which settings another account changed: no page shows that to a user
    // without the permission just asked.
    if ($change['kind'] === 'config') {
      return FALSE;
    }
    $entity = $this->entityTypeManager->hasDefinition($change['entity_type']) ? $this->entityTypeManager->getStorage($change['entity_type'])->load($change['id']) : NULL;
    return $entity !== NULL && $entity->access('view', $this->currentUser);
  }

  /**
   * A change in a few words.
   */
  protected function describe(array $change, bool $named = TRUE): array {
    return $change['kind'] === 'config'
      ? ['op' => $change['op'], 'config' => $named ? $change['name'] : '(not shown: this user may not view it)']
      : [
        'op' => $change['op'],
        'entity_type' => $change['entity_type'],
        'id' => $change['id'],
        'label' => $named ? ($change['label'] ?? '') : '(not shown: this user may not view it)',
      ];
  }

}
