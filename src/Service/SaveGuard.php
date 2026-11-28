<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Entity\Plugin\Validation\Constraint\EntityChangedConstraint;
use Drupal\content_moderation\Plugin\Validation\Constraint\ModerationStateConstraint;
use Drupal\workspaces\Plugin\Validation\Constraint\EntityWorkspaceConflictConstraint;

/**
 * Drupal's validation of every entity a tool saves.
 *
 * The tools saved entities and config without it: an email "nope", a
 * reference to nothing, an image effect with no width were stored and the
 * call said success. A tool call runs this before each save (from
 * hook_entity_presave), so one rule covers every tool and every entity a
 * tool saves on the way. Only what the save adds is refused: a value that
 * was wrong before does not stop an unrelated change. Saves outside a tool
 * call are not looked at.
 */
final class SaveGuard {

  public function __construct(
    private readonly McpToolCallContext $toolCallContext,
  ) {}

  /**
   * Refuses the save when it adds a violation.
   *
   * @throws \Drupal\mcp_tools\Service\SaveRefusedException
   *   With what is wrong, field by field.
   */
  public function check(EntityInterface $entity): void {
    if (!$this->toolCallContext->isActive()) {
      return;
    }
    // Content Moderation's own record of a revision's state: it saves it
    // itself and never validates it, and Drupal's check of untranslatable
    // fields fails on every pending revision of it on a type that can be
    // translated. The state is checked on the content (core's moderation
    // state constraint). With it checked here, an edit of a waiting draft
    // was refused on every such type (seen 2026-11-27).
    if ($entity->getEntityTypeId() === 'content_moderation_state') {
      return;
    }
    // Before validate(): on PostgreSQL its lookup of a name as an id is a
    // database error, which would let the save go on into the same error.
    if ($entity instanceof FieldableEntityInterface && ($names = EntityReferences::nameForId($entity)) !== NULL) {
      throw new SaveRefusedException($names);
    }
    $always = [];
    try {
      $now = self::violations($entity, $always);
    }
    catch (\Throwable $e) {
      // Where Drupal cannot validate (a config entity half built), the save
      // goes on as it would without this.
      return;
    }
    if ($now === []) {
      return;
    }
    $original = NULL;
    if (!$entity->isNew()) {
      // getOriginal() came with Drupal 11.2; before, the "original" property.
      $original = method_exists($entity, 'getOriginal') ? $entity->getOriginal() : ($entity->original ?? NULL);
    }
    try {
      $new = $original === NULL ? $now : array_diff($now, self::violations($original));
    }
    catch (\Throwable $e) {
      $new = $now;
    }
    // A refused transition, or content another workspace changes, is about
    // this save and this user, not the values. The unchanged content fails
    // the same way, so the difference dropped it: an author who may only
    // make drafts kept "published", and the edit went live with no review
    // (found 2026-11-29). These are never dropped.
    $new = array_values(array_unique(array_merge($always, $new)));
    if ($new === []) {
      return;
    }
    throw new SaveRefusedException(sprintf('Nothing was saved: the %s does not pass Drupal\'s validation. %s', $entity->getEntityTypeId(), implode(' ', array_unique($new))));
  }

  /**
   * The violations of an entity, as "path: message" lines.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string[] $always
   *   Gets the lines of the violations that are about the save and the
   *   user rather than the values: a workflow transition, a workspace.
   *
   * @return string[]
   *   One line a violation.
   */
  private static function violations(EntityInterface $entity, array &$always = []): array {
    if ($entity instanceof FieldableEntityInterface) {
      $list = $entity->validate();
    }
    elseif ($entity instanceof FieldStorageDefinitionInterface || $entity instanceof FieldDefinitionInterface) {
      // Field storage and field config check themselves on save, and their
      // typed data validation leaves a reference in the field definitions
      // that Drupal then cannot cache ("Serialization of WeakReference").
      return [];
    }
    elseif ($entity instanceof ConfigEntityInterface) {
      $list = $entity->getTypedData()->validate();
    }
    else {
      return [];
    }
    $lines = [];
    foreach ($list as $violation) {
      // "Modified by another user" guards a form someone has open. A tool
      // has none, and a long STDIO session keeps the request time it started
      // with: every update after a create would look stale.
      if ($violation->getConstraint() instanceof EntityChangedConstraint) {
        continue;
      }
      $path = (string) $violation->getPropertyPath();
      $line = ($path !== '' ? $path . ': ' : '') . strip_tags((string) $violation->getMessage());
      $lines[] = $line;
      if ($violation->getConstraint() instanceof ModerationStateConstraint || $violation->getConstraint() instanceof EntityWorkspaceConflictConstraint) {
        $always[] = $line;
      }
    }
    return $lines;
  }

}
