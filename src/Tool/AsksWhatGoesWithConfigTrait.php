<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Tool;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\ContentAtStake;

/**
 * For a tool that deletes config: the question names what goes with it.
 *
 * The person who is asked before the delete sees the other config Drupal
 * would delete or change with it, as on Drupal's own delete form. A tool
 * uses this with AsksFirstInterface and says which config a call deletes.
 */
trait AsksWhatGoesWithConfigTrait {

  /**
   * The config a call with these arguments deletes, or NULL.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   */
  abstract protected function configToDelete(array $arguments): ?ConfigEntityInterface;

  /**
   * Why this call needs a yes from a person, if it does.
   *
   * @param array<string, mixed> $arguments
   *   The arguments of the call.
   *
   * @return string|null
   *   What goes or changes with it, content included, or NULL where nothing.
   */
  public function reasonToAsk(array $arguments): ?string {
    try {
      $entity = $this->configToDelete($arguments);
      return $entity instanceof ConfigEntityInterface
        ? ConfigDependents::question($entity, ContentAtStake::question(\Drupal::entityTypeManager(), $entity, !empty($arguments['force'])))
        : NULL;
    }
    catch (\Throwable) {
      // The call itself will say what is wrong.
      return NULL;
    }
  }

  /**
   * A config entity by its type and id, or NULL.
   */
  protected static function configEntity(string $entityTypeId, mixed $id): ?ConfigEntityInterface {
    if (!is_string($id) && !is_int($id) || $id === '' || !\Drupal::entityTypeManager()->hasDefinition($entityTypeId)) {
      return NULL;
    }
    $entity = \Drupal::entityTypeManager()->getStorage($entityTypeId)->load($id);
    return $entity instanceof ConfigEntityInterface ? $entity : NULL;
  }

}
