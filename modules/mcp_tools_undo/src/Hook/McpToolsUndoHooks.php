<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_undo\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Writes down what a tool call changes, so that it can be undone.
 *
 * Drupal 11.1 and later call these. Drupal 10 calls the #[LegacyHook]
 * functions in mcp_tools_undo.module, which hand the work to this class.
 */
final class McpToolsUndoHooks {

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    if ($this->journaled($entity)) {
      \Drupal::service('mcp_tools_undo.journal')->entityMade($entity);
    }
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    if ($this->journaled($entity)) {
      \Drupal::service('mcp_tools_undo.journal')->entityChanged($entity);
    }
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    if ($this->journaled($entity)) {
      \Drupal::service('mcp_tools_undo.journal')->entityDeleted($entity);
    }
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    \Drupal::service('mcp_tools_undo.journal')->removeOld();
  }

  /**
   * Whether a change to this entity goes into the journal.
   *
   * No tool call can run before its context exists: other saves stop here.
   */
  private function journaled(EntityInterface $entity): bool {
    // Not the journal's own entity, and not Content Moderation's record of a
    // revision's state: that one follows the content it belongs to, and an
    // undo of it by itself was a second, wrong change.
    return $entity instanceof ContentEntityInterface
      && !in_array($entity->getEntityTypeId(), ['mcp_tool_call', 'content_moderation_state'], TRUE)
      && \Drupal::getContainer()->initialized('mcp_tools.tool_call_context');
  }

}
