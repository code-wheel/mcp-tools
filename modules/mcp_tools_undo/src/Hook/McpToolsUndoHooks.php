<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_undo\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\SaveRefusedException;
use Drupal\mcp_tools_undo\Service\ChangeJournal;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Writes down what a tool call changes, so that it can be undone.
 */
final class McpToolsUndoHooks {

  /**
   * Constructs the hooks.
   *
   * Optional, as in the base module's hooks: before the cache rebuild that
   * follows an update, Drupal makes this class without arguments, and each
   * save on the site comes by here.
   */
  public function __construct(
    #[AutowireServiceClosure('mcp_tools_undo.journal')]
    private readonly ?\Closure $journal = NULL,
  ) {}

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    if ($this->journaled($entity)) {
      $this->journal()->entityMade($entity);
    }
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    if ($this->journaled($entity)) {
      $this->journal()->entityChanged($entity);
    }
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    if ($this->journaled($entity)) {
      $this->journal()->entityDeleted($entity);
    }
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    if ($this->journal !== NULL) {
      $this->journal()->removeOld();
    }
  }

  /**
   * The journal, made when it is needed.
   *
   * @throws \Drupal\mcp_tools\Service\SaveRefusedException
   *   Where there is none yet: the change would be one that cannot be
   *   undone. Drupal takes it back, as for any error in these hooks.
   */
  private function journal(): ChangeJournal {
    if ($this->journal === NULL) {
      throw new SaveRefusedException('MCP Tools was updated and the caches are not rebuilt yet, so this change cannot be noted for undo. Nothing was changed. Run "drush cr" first.');
    }
    return ($this->journal)();
  }

  /**
   * Whether a change to this entity goes into the journal.
   *
   * A save that is not a tool's stops here, without building a service.
   */
  private function journaled(EntityInterface $entity): bool {
    // Not the journal's own entity, and not Content Moderation's record of a
    // revision's state: that one follows the content it belongs to, and an
    // undo of it by itself was a second, wrong change.
    return $entity instanceof ContentEntityInterface
      && !in_array($entity->getEntityTypeId(), ['mcp_tool_call', 'content_moderation_state'], TRUE)
      && McpToolCallContext::isRunning();
  }

}
