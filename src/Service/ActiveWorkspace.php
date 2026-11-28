<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Entity\EntityInterface;

/**
 * The core workspace a tool call works in, if any.
 *
 * In a workspace a save is a pending revision there, and a load gives the
 * workspace's version: not what the live site shows.
 */
final class ActiveWorkspace {

  /**
   * The workspace of this request, or NULL on the live site.
   */
  public static function get(): ?EntityInterface {
    if (!\Drupal::hasContainer() || !\Drupal::hasService('workspaces.manager')) {
      return NULL;
    }
    $manager = \Drupal::service('workspaces.manager');
    return $manager->hasActiveWorkspace() ? $manager->getActiveWorkspace() : NULL;
  }

}
