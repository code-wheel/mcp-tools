<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_image_styles\Service;

use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\image\ImageEffectManager;
use Drupal\image\ImageStyleInterface;

/**
 * Service for image style operations.
 */
class ImageStyleService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ImageEffectManager $imageEffectManager,
    protected ?ConfigManagerInterface $configManager = NULL,
  ) {}

  /**
   * List all image styles.
   *
   * @return array
   *   List of image styles with their configurations.
   */
  public function listImageStyles(): array {
    $storage = $this->entityTypeManager->getStorage('image_style');
    $styles = $storage->loadMultiple();

    $result = [];
    foreach ($styles as $style) {
      assert($style instanceof ImageStyleInterface);
      $effects = [];
      foreach ($style->getEffects() as $effect) {
        $effects[] = [
          'uuid' => $effect->getUuid(),
          'id' => $effect->getPluginId(),
          'label' => $effect->label(),
          'weight' => $effect->getWeight(),
          'configuration' => $effect->getConfiguration(),
        ];
      }

      $result[] = [
        'id' => $style->id(),
        'label' => $style->label(),
        'effects_count' => count($effects),
        'effects' => $effects,
      ];
    }

    return [
      'total' => count($result),
      'styles' => $result,
    ];
  }

  /**
   * Get a specific image style.
   *
   * @param string $styleId
   *   The image style ID.
   *
   * @return array|null
   *   The image style details or null if not found.
   */
  public function getImageStyle(string $styleId): ?array {
    $storage = $this->entityTypeManager->getStorage('image_style');
    $style = $storage->load($styleId);

    if (!$style instanceof ImageStyleInterface) {
      return NULL;
    }

    $effects = [];
    foreach ($style->getEffects() as $effect) {
      $effects[] = [
        'uuid' => $effect->getUuid(),
        'id' => $effect->getPluginId(),
        'label' => $effect->label(),
        'weight' => $effect->getWeight(),
        'configuration' => $effect->getConfiguration(),
      ];
    }

    return [
      'id' => $style->id(),
      'label' => $style->label(),
      'effects' => $effects,
    ];
  }

  /**
   * Create a new image style.
   *
   * @param string $id
   *   Machine name for the style.
   * @param string $label
   *   Human-readable label.
   *
   * @return array
   *   Result with created style info.
   */
  public function createImageStyle(string $id, string $label): array {
    $storage = $this->entityTypeManager->getStorage('image_style');

    // Check if already exists.
    if ($storage->load($id)) {
      return [
        'success' => FALSE,
        'error' => "Image style '$id' already exists.",
        'code' => 'ALREADY_EXISTS',
      ];
    }

    // Validate machine name.
    if (!preg_match('/^[a-z0-9_]+$/', $id)) {
      return [
        'success' => FALSE,
        'error' => "Invalid machine name '$id'. Use only lowercase letters, numbers, and underscores.",
        'code' => 'VALIDATION_ERROR',
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('image_style')) !== NULL) {
      return $denied;
    }
    $style = $storage->create([
      'name' => $id,
      'label' => $label,
    ]);
    $style->save();

    return [
      'success' => TRUE,
      'message' => "Image style '$label' created successfully.",
      'id' => $style->id(),
      'label' => $style->label(),
    ];
  }

  /**
   * Delete an image style.
   *
   * @param string $styleId
   *   The image style ID.
   * @param bool $force
   *   Whether to force deletion.
   *
   * @return array
   *   Result of the deletion.
   */
  public function deleteImageStyle(string $styleId, bool $force = FALSE): array {
    $storage = $this->entityTypeManager->getStorage('image_style');
    $style = $storage->load($styleId);

    if (!$style instanceof ImageStyleInterface) {
      return [
        'success' => FALSE,
        'error' => "Image style '$styleId' not found.",
        'code' => 'NOT_FOUND',
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($style, 'delete')) !== NULL) {
      return $denied;
    }

    // Check for usage in fields.
    // What Drupal deletes or changes with the style, asked the way its own
    // delete form asks. The tool looked in the displays itself (and for the
    // widget's preview style in the wrong place), so a responsive image
    // style made of this one was deleted with it, with no word.
    $dependents = ConfigDependents::of($style, $this->configManager);
    $usage = array_column(array_merge($dependents['delete'], $dependents['update']), 'name');
    if ($usage !== [] && !$force) {
      return [
        'success' => FALSE,
        'error' => "Image style '$styleId' is in use. " . ConfigDependents::words($dependents, FALSE) . ' Use force=true to delete anyway.',
        'code' => 'ENTITY_IN_USE',
        'usage' => $usage,
      ];
    }

    $label = $style->label();
    $style->delete();

    return [
      'success' => TRUE,
      'message' => trim("Image style '$label' deleted successfully. " . ConfigDependents::words($dependents, TRUE)),
      'also_deleted' => array_column($dependents['delete'], 'name'),
      'changed' => array_column($dependents['update'], 'name'),
    ];
  }

  /**
   * Add an effect to an image style.
   *
   * @param string $styleId
   *   The image style ID.
   * @param string $effectId
   *   The effect plugin ID (e.g., 'image_scale', 'image_crop').
   * @param array $configuration
   *   Effect configuration.
   *
   * @return array
   *   Result of adding the effect.
   */
  public function addImageEffect(string $styleId, string $effectId, array $configuration = []): array {
    $storage = $this->entityTypeManager->getStorage('image_style');
    $style = $storage->load($styleId);

    if (!$style instanceof ImageStyleInterface) {
      return [
        'success' => FALSE,
        'error' => "Image style '$styleId' not found.",
        'code' => 'NOT_FOUND',
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($style, 'update')) !== NULL) {
      return $denied;
    }

    // Validate effect exists.
    $definitions = $this->imageEffectManager->getDefinitions();
    if (!isset($definitions[$effectId])) {
      return [
        'success' => FALSE,
        'error' => "Unknown image effect '$effectId'. Use list_image_effects to see available effects.",
        'code' => 'VALIDATION_ERROR',
        'available_effects' => array_keys($definitions),
      ];
    }

    // A setting the effect does not have was stored as it was, and a scale
    // given "widht" had no width: the effect did nothing, and the tool said
    // it was added. The effect's own defaults name the settings it has.
    $known = array_keys($this->imageEffectManager->createInstance($effectId)->defaultConfiguration());
    $unknown = array_diff(array_keys($configuration), $known);
    if ($unknown !== []) {
      return [
        'success' => FALSE,
        'error' => "The effect '$effectId' has no setting " . implode(', ', $unknown) . '. Its settings: ' . ($known === [] ? 'none' : implode(', ', $known)) . '.',
        'code' => 'VALIDATION_ERROR',
      ];
    }

    // As Drupal's image style form adds one: after the effects there are,
    // with the settings as its data. The effect had no weight, which
    // Drupal's validation refuses.
    $weight = 0;
    foreach ($style->getEffects() as $effect) {
      $weight = max($weight, $effect->getWeight() + 1);
    }
    $effectConfig = [
      'id' => $effectId,
      'data' => $configuration,
      'weight' => $weight,
    ];

    $uuid = $style->addImageEffect($effectConfig);
    $style->save();

    return [
      'success' => TRUE,
      'message' => "Effect '$effectId' added to image style '$styleId'.",
      'effect_uuid' => $uuid,
    ];
  }

  /**
   * Remove an effect from an image style.
   *
   * @param string $styleId
   *   The image style ID.
   * @param string $effectUuid
   *   The UUID of the effect to remove.
   *
   * @return array
   *   Result of removing the effect.
   */
  public function removeImageEffect(string $styleId, string $effectUuid): array {
    $storage = $this->entityTypeManager->getStorage('image_style');
    $style = $storage->load($styleId);

    if (!$style instanceof ImageStyleInterface) {
      return [
        'success' => FALSE,
        'error' => "Image style '$styleId' not found.",
        'code' => 'NOT_FOUND',
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($style, 'update')) !== NULL) {
      return $denied;
    }

    // Check effect exists.
    $effect = $style->getEffect($effectUuid);
    if (!$effect) {
      return [
        'success' => FALSE,
        'error' => "Effect '$effectUuid' not found in image style '$styleId'.",
        'code' => 'NOT_FOUND',
      ];
    }

    $effectLabel = $effect->label();
    $style->deleteImageEffect($effect);
    $style->save();

    return [
      'success' => TRUE,
      'message' => "Effect '$effectLabel' removed from image style '$styleId'.",
    ];
  }

  /**
   * List available image effects.
   *
   * @return array
   *   List of available image effect plugins.
   */
  public function listImageEffects(): array {
    $definitions = $this->imageEffectManager->getDefinitions();
    $effects = [];

    foreach ($definitions as $id => $definition) {
      $effects[] = [
        'id' => $id,
        'label' => (string) $definition['label'],
        'description' => (string) ($definition['description'] ?? ''),
      ];
    }

    return [
      'total' => count($effects),
      'effects' => $effects,
    ];
  }

}
