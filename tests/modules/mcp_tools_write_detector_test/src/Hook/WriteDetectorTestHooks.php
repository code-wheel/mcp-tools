<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_write_detector_test\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Tells the write detector about every entity write.
 */
final class WriteDetectorTestHooks {

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    $this->wrote('created', $entity);
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    $this->wrote('changed', $entity);
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    $this->wrote('deleted', $entity);
  }

  /**
   * Tells the detector.
   */
  private function wrote(string $what, EntityInterface $entity): void {
    \Drupal::service('mcp_tools_write_detector_test.detector')->wrote($what . ' ' . $entity->getEntityTypeId() . ' ' . $entity->id());
  }

}
