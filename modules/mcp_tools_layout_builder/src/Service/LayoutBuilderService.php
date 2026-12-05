<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_layout_builder\Service;

use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\layout_builder\LayoutTempstoreRepositoryInterface;
use Drupal\layout_builder\SectionStorage\SectionStorageManagerInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Layout\LayoutDefinition;
use Drupal\Core\Layout\LayoutPluginManagerInterface;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\AuditLogger;

/**
 * Service for Layout Builder management.
 */
class LayoutBuilderService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityDisplayRepositoryInterface $entityDisplayRepository,
    protected LayoutPluginManagerInterface $layoutPluginManager,
    protected BlockManagerInterface $blockManager,
    protected UuidInterface $uuid,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ?LayoutTempstoreRepositoryInterface $tempstore = NULL,
    protected ?SectionStorageManagerInterface $sectionStorageManager = NULL,
  ) {}

  /**
   * A refusal while an editor has unsaved changes to this layout.
   *
   * Layout Builder keeps an editor's changes in its tempstore until they
   * save, and their save writes the whole layout back: what a tool changed
   * in between was lost without a word.
   *
   * @return array|null
   *   The refusal, or NULL when no one has unsaved changes.
   */
  protected function unsavedByAnEditor(object $display): ?array {
    if ($this->tempstore === NULL || $this->sectionStorageManager === NULL) {
      return NULL;
    }
    $storage = $this->sectionStorageManager->load('defaults', [
      'display' => EntityContext::fromEntity($display),
      'view_mode' => new Context(new ContextDefinition('string'), $display->getMode()),
    ]);
    if ($storage === NULL || !$this->tempstore->has($storage)) {
      return NULL;
    }
    return [
      'success' => FALSE,
      'error' => sprintf('Someone has unsaved changes to the layout of %s.%s in the Layout Builder. Their save would overwrite this change, so nothing was changed. Ask them to save or discard theirs first.', $display->getTargetEntityTypeId(), $display->getTargetBundle()),
      'code' => 'LAYOUT_BEING_EDITED',
    ];
  }

  /**
   * A block's configuration as Layout Builder's own form saves it.
   *
   * Only the id was saved. A field block needs its context mapping (the
   * entity the layout is of): without it the block cannot get its context,
   * and a page of that bundle may fail to render.
   */
  protected function blockConfiguration(string $blockId): array {
    $plugin = $this->blockManager->createInstance($blockId);
    $configuration = ['id' => $blockId, 'label_display' => '0'] + $plugin->getConfiguration();
    $known = [
      'entity' => 'layout_builder.entity',
      'view_mode' => 'view_mode',
      'user' => '@user.current_user_context:current_user',
    ];
    if (method_exists($plugin, 'getContextDefinitions')) {
      foreach (array_keys($plugin->getContextDefinitions()) as $name) {
        if (isset($known[$name])) {
          $configuration['context_mapping'][$name] = $known[$name];
        }
      }
    }
    return $configuration;
  }

  /**
   * Enable Layout Builder for a content type.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   *
   * @return array
   *   Result with success status.
   */
  public function enableLayoutBuilder(string $entityType, string $bundle): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->getOrCreateDisplay($entityType, $bundle);
    if (!$display) {
      return [
        'success' => FALSE,
        'error' => "Could not load or create display for $entityType.$bundle.",
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($display, 'update')) !== NULL) {
      return $denied;
    }

    try {
      // Enable Layout Builder on the display.
      $display->enableLayoutBuilder();
      $display->save();

      $this->auditLogger->logSuccess('enable_layout_builder', 'entity_view_display', "$entityType.$bundle", [
        'entity_type' => $entityType,
        'bundle' => $bundle,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'layout_builder_enabled' => TRUE,
          'message' => "Layout Builder enabled for $entityType.$bundle.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('enable_layout_builder', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to enable Layout Builder: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Disable Layout Builder for a content type.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   *
   * @return array
   *   Result with success status.
   */
  public function disableLayoutBuilder(string $entityType, string $bundle): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle, TRUE);
    }
    // Drupal's access, as on the site itself (EntityAccess): before anything
    // else is said of the layout.
    if (($denied = EntityAccess::denied($display, 'update')) !== NULL) {
      return $denied;
    }

    if (($unsaved = $this->unsavedByAnEditor($display)) !== NULL) {
      return $unsaved;
    }

    if (($refusal = ContentAtStake::refusal($this->accessManager, $this->countCustomLayouts($entityType, $bundle, TRUE), 'custom layouts or drafts of them')) !== NULL) {
      return $refusal;
    }

    try {
      $display->disableLayoutBuilder();
      $display->save();

      $this->auditLogger->logSuccess('disable_layout_builder', 'entity_view_display', "$entityType.$bundle", [
        'entity_type' => $entityType,
        'bundle' => $bundle,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'layout_builder_enabled' => FALSE,
          'message' => "Layout Builder disabled for $entityType.$bundle.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('disable_layout_builder', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to disable Layout Builder: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * How many items of a bundle have a custom layout now.
   */
  public function countCustomLayouts(string $entityType, string $bundle, bool $revisions = FALSE): int {
    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display || !$display->isLayoutBuilderEnabled() || !$display->isOverridable()) {
      return 0;
    }
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL) {
      return 0;
    }
    $query = $this->entityTypeManager->getStorage($entityType)->getQuery()->accessCheck(FALSE)->exists('layout_builder__layout');
    // Items in the trash lose theirs too, and with $revisions so does a draft.
    $query->addMetaData('trash', 'ignore');
    if ($revisions && $definition->isRevisionable()) {
      $query->allRevisions();
    }
    if ($bundleKey = $definition->getKey('bundle')) {
      $query->condition($bundleKey, $bundle);
    }
    return (int) $query->count()->execute();
  }

  /**
   * Toggle per-entity overrides (custom layouts).
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   * @param bool $allow
   *   Whether to allow custom layouts.
   *
   * @return array
   *   Result with success status.
   */
  public function allowCustomLayouts(string $entityType, string $bundle, bool $allow): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle);
    }
    // Drupal's access, as on the site itself (EntityAccess): before anything
    // else is said of the layout.
    if (($denied = EntityAccess::denied($display, 'update')) !== NULL) {
      return $denied;
    }

    if (!$display->isLayoutBuilderEnabled()) {
      return $this->noLayout($entityType, $bundle);
    }

    if (($unsaved = $this->unsavedByAnEditor($display)) !== NULL) {
      return $unsaved;
    }

    if (!$allow && ($refusal = ContentAtStake::refusal($this->accessManager, $this->countCustomLayouts($entityType, $bundle, TRUE), 'custom layouts or drafts of them')) !== NULL) {
      return $refusal;
    }

    try {
      $display->setOverridable($allow);
      $display->save();

      $this->auditLogger->logSuccess('allow_custom_layouts', 'entity_view_display', "$entityType.$bundle", [
        'entity_type' => $entityType,
        'bundle' => $bundle,
        'allow_custom' => $allow,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'allow_custom_layouts' => $allow,
          'message' => "Custom layouts " . ($allow ? 'enabled' : 'disabled') . " for $entityType.$bundle.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('allow_custom_layouts', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to update custom layouts setting: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Get default layout sections for a content type.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   *
   * @return array
   *   Result with success status and sections data.
   */
  public function getLayout(string $entityType, string $bundle): array {
    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle);
    }

    if (!$display->isLayoutBuilderEnabled()) {
      return $this->noLayout($entityType, $bundle);
    }

    try {
      $sections = $display->getSections();
      $sectionsData = [];

      foreach ($sections as $delta => $section) {
        $sectionData = [
          'delta' => $delta,
          'layout_id' => $section->getLayoutId(),
          'layout_settings' => $section->getLayoutSettings(),
          'components' => [],
        ];

        foreach ($section->getComponents() as $uuid => $component) {
          $sectionData['components'][] = [
            'uuid' => $uuid,
            'region' => $component->getRegion(),
            'plugin_id' => $component->getPluginId(),
            'weight' => $component->getWeight(),
            'configuration' => $component->get('configuration'),
          ];
        }

        $sectionsData[] = $sectionData;
      }

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'layout_builder_enabled' => TRUE,
          'allow_custom_layouts' => $display->isOverridable(),
          'sections' => $sectionsData,
          'section_count' => count($sectionsData),
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to get layout: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Add a section to the layout.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   * @param string $layoutId
   *   The layout plugin ID (e.g., 'layout_onecol', 'layout_twocol_section').
   * @param int $delta
   *   The position to insert the section at.
   *
   * @return array
   *   Result with success status.
   */
  public function addSection(string $entityType, string $bundle, string $layoutId, int $delta): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle);
    }
    // Drupal's access, as on the site itself (EntityAccess): before anything
    // else is said of the layout.
    if (($denied = EntityAccess::denied($display, 'update') ?? EntityAccess::permissionDenied('configure any layout', 'change a layout')) !== NULL) {
      return $denied;
    }

    if (!$display->isLayoutBuilderEnabled()) {
      return $this->noLayout($entityType, $bundle);
    }

    // Validate layout plugin.
    if (!$this->layoutPluginManager->hasDefinition($layoutId)) {
      return [
        'success' => FALSE,
        'error' => "Layout plugin '$layoutId' not found. Use mcp_layout_list_plugins to see available layouts.",
      ];
    }

    if (($unsaved = $this->unsavedByAnEditor($display)) !== NULL) {
      return $unsaved;
    }

    try {
      $section = new Section($layoutId);
      // Past the end, Drupal appends: the answer gave the position asked,
      // and the next call with it found nothing there.
      $delta = max(0, min($delta, count($display->getSections())));
      $display->insertSection($delta, $section);
      $display->save();
      // What goes in it: two models put a block in the columns but never
      // the field the task named, as nothing said a field is a block too.
      $definition = $this->layoutPluginManager->getDefinition($layoutId, FALSE);
      $regions = $definition instanceof LayoutDefinition ? $definition->getRegionNames() : [];
      $fields = array_keys(array_filter((array) $this->blockManager->getDefinitions(), static fn($definition, string $id): bool => str_starts_with($id, "field_block:$entityType:$bundle:"), ARRAY_FILTER_USE_BOTH));
      $own = array_values(array_filter($fields, static fn(string $id): bool => str_contains($id, ':field_')));
      $field = $own[0] ?? $fields[0] ?? NULL;

      $this->auditLogger->logSuccess('add_section', 'entity_view_display', "$entityType.$bundle", [
        'layout_id' => $layoutId,
        'delta' => $delta,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'layout_id' => $layoutId,
          'delta' => $delta,
          'section_count' => count($display->getSections()),
          'regions' => $regions,
          'message' => "Section with layout '$layoutId' added at position $delta." . ($regions !== [] ? ' Its regions: ' . implode(', ', $regions) . '.' : '')
            . " Put a block in with mcp_layout_add_block (section_delta $delta, region)"
            . ($field !== NULL ? "; a field is a block too, such as $field." : '.'),
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('add_section', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to add section: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Remove a section from the layout.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   * @param int $delta
   *   The section delta to remove.
   *
   * @return array
   *   Result with success status.
   */
  public function removeSection(string $entityType, string $bundle, int $delta): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle);
    }
    // Drupal's access, as on the site itself (EntityAccess): before anything
    // else is said of the layout.
    if (($denied = EntityAccess::denied($display, 'update') ?? EntityAccess::permissionDenied('configure any layout', 'change a layout')) !== NULL) {
      return $denied;
    }

    if (!$display->isLayoutBuilderEnabled()) {
      return $this->noLayout($entityType, $bundle);
    }

    $sections = $display->getSections();
    if (!isset($sections[$delta])) {
      return [
        'success' => FALSE,
        'error' => "Section at delta $delta not found. Available deltas: 0-" . (count($sections) - 1),
      ];
    }

    if (($unsaved = $this->unsavedByAnEditor($display)) !== NULL) {
      return $unsaved;
    }

    try {
      $display->removeSection($delta);
      $display->save();

      $this->auditLogger->logSuccess('remove_section', 'entity_view_display', "$entityType.$bundle", [
        'delta' => $delta,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'removed_delta' => $delta,
          'section_count' => count($display->getSections()),
          'message' => "Section at position $delta removed.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('remove_section', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to remove section: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Add a block to a section.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   * @param int $sectionDelta
   *   The section delta to add the block to.
   * @param string $region
   *   The region within the section.
   * @param string $blockId
   *   The block plugin ID.
   *
   * @return array
   *   Result with success status.
   */
  public function addBlock(string $entityType, string $bundle, int $sectionDelta, string $region, string $blockId): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle);
    }
    // Drupal's access, as on the site itself (EntityAccess): before anything
    // else is said of the layout.
    if (($denied = EntityAccess::denied($display, 'update') ?? EntityAccess::permissionDenied('configure any layout', 'change a layout')) !== NULL) {
      return $denied;
    }

    if (!$display->isLayoutBuilderEnabled()) {
      return $this->noLayout($entityType, $bundle);
    }

    $sections = $display->getSections();
    if (!isset($sections[$sectionDelta])) {
      return [
        'success' => FALSE,
        'error' => "Section at delta $sectionDelta not found.",
      ];
    }

    // Validate block plugin.
    if (!$this->blockManager->hasDefinition($blockId)) {
      return [
        'success' => FALSE,
        'error' => $this->unknownBlock($entityType, $bundle, $blockId),
      ];
    }

    // Validate region exists in layout.
    $section = $sections[$sectionDelta];
    $layoutDefinition = $this->layoutPluginManager->getDefinition($section->getLayoutId());
    $regions = $layoutDefinition->getRegions();
    if (!isset($regions[$region])) {
      return [
        'success' => FALSE,
        'error' => "Region '$region' not found in layout. Available regions: " . implode(', ', array_keys($regions)),
      ];
    }

    if (($unsaved = $this->unsavedByAnEditor($display)) !== NULL) {
      return $unsaved;
    }

    try {
      $componentUuid = $this->uuid->generate();
      $component = new SectionComponent($componentUuid, $region, $this->blockConfiguration($blockId));
      // The section is the object the display holds, so the change is in
      // the display already. setSection() is protected on Drupal 10.
      $section->appendComponent($component);
      $display->save();

      $this->auditLogger->logSuccess('add_block', 'entity_view_display', "$entityType.$bundle", [
        'section_delta' => $sectionDelta,
        'region' => $region,
        'block_id' => $blockId,
        'component_uuid' => $componentUuid,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'section_delta' => $sectionDelta,
          'region' => $region,
          'block_id' => $blockId,
          'component_uuid' => $componentUuid,
          'message' => "Block '$blockId' added to section $sectionDelta, region '$region'.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('add_block', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to add block: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Remove a block from the layout.
   *
   * @param string $entityType
   *   The entity type (e.g., 'node').
   * @param string $bundle
   *   The bundle/content type machine name.
   * @param string $blockUuid
   *   The UUID of the block component to remove.
   *
   * @return array
   *   Result with success status.
   */
  public function removeBlock(string $entityType, string $bundle, string $blockUuid): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $display = $this->loadDisplay($entityType, $bundle);
    if (!$display) {
      return $this->noLayout($entityType, $bundle);
    }
    // Drupal's access, as on the site itself (EntityAccess): before anything
    // else is said of the layout.
    if (($denied = EntityAccess::denied($display, 'update') ?? EntityAccess::permissionDenied('configure any layout', 'change a layout')) !== NULL) {
      return $denied;
    }

    if (!$display->isLayoutBuilderEnabled()) {
      return $this->noLayout($entityType, $bundle);
    }

    // Find the section containing the block.
    $sections = $display->getSections();
    $found = FALSE;
    $foundSectionDelta = NULL;

    foreach ($sections as $delta => $section) {
      $component = $section->getComponent($blockUuid);
      if ($component) {
        $found = TRUE;
        $foundSectionDelta = $delta;
        break;
      }
    }

    if (!$found) {
      return [
        'success' => FALSE,
        'error' => "Block with UUID '$blockUuid' not found in any section. Use mcp_layout_get to see current layout sections and blocks.",
      ];
    }

    if (($unsaved = $this->unsavedByAnEditor($display)) !== NULL) {
      return $unsaved;
    }

    try {
      $section = $sections[$foundSectionDelta];
      $section->removeComponent($blockUuid);
      $display->save();

      $this->auditLogger->logSuccess('remove_block', 'entity_view_display', "$entityType.$bundle", [
        'block_uuid' => $blockUuid,
        'section_delta' => $foundSectionDelta,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'removed_block_uuid' => $blockUuid,
          'section_delta' => $foundSectionDelta,
          'message' => "Block with UUID '$blockUuid' removed from section $foundSectionDelta.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('remove_block', 'entity_view_display', "$entityType.$bundle", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to remove block: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * List available layout plugins.
   *
   * @return array
   *   Result with available layout plugins.
   */
  public function listLayoutPlugins(): array {
    try {
      $definitions = $this->layoutPluginManager->getDefinitions();
      $layouts = [];

      foreach ($definitions as $id => $definition) {
        $regions = [];
        foreach ($definition->getRegions() as $regionId => $regionInfo) {
          $regions[$regionId] = $regionInfo['label'] ?? $regionId;
        }

        $layouts[] = [
          'id' => $id,
          'label' => (string) $definition->getLabel(),
          'category' => (string) $definition->getCategory(),
          'regions' => $regions,
          'default_region' => $definition->getDefaultRegion(),
        ];
      }

      // Sort by category and label.
      usort($layouts, function ($a, $b) {
        $categoryCompare = strcmp($a['category'], $b['category']);
        if ($categoryCompare !== 0) {
          return $categoryCompare;
        }
        return strcmp($a['label'], $b['label']);
      });

      return [
        'success' => TRUE,
        'data' => [
          'layouts' => $layouts,
          'count' => count($layouts),
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to list layout plugins: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Load an entity view display.
   *
   * @param string $entityType
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param string $viewMode
   *   The view mode (default: 'default').
   *
   * @return \Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay|null
   *   The display entity or NULL.
   */
  protected function loadDisplay(string $entityType, string $bundle, string $viewMode = 'default') {
    $displayId = "$entityType.$bundle.$viewMode";
    return $this->entityTypeManager->getStorage('entity_view_display')->load($displayId);
  }

  /**
   * Why there is no layout to work on, and what to call.
   *
   * A section or block asked for before Layout Builder was on answered
   * "Display for node.page not found", which names no way on: in the
   * framework's model runs on beta32 models tried again 17 times.
   */
  protected function noLayout(string $entityType, string $bundle, bool $turningOff = FALSE): array {
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL) {
      return ['success' => FALSE, 'error' => "There is no entity type '$entityType'."];
    }
    $bundleType = $definition->getBundleEntityType();
    $bundles = $bundleType ? array_keys($this->entityTypeManager->getStorage($bundleType)->loadMultiple()) : [$entityType];
    if (!in_array($bundle, $bundles, TRUE)) {
      $known = $bundles === [] ? 'It has no types yet.' : 'Its types: ' . implode(', ', $bundles) . '.';
      return ['success' => FALSE, 'error' => "$entityType has no type '$bundle'. $known"];
    }
    return [
      'success' => FALSE,
      'error' => $turningOff
        ? "Layout Builder is not on for $entityType.$bundle, so there is nothing to turn off."
        : "Layout Builder is not on for $entityType.$bundle. Turn it on with mcp_layout_enable first.",
    ];
  }

  /**
   * The refusal of a block id there is no block for, with the one meant.
   *
   * For field_block:node:page:field_code models wrote field_code,
   * field_block:page:field_code, entity_field:page:field_code and
   * field_block:node.field_code. A part that is a field of the bundle names
   * its block.
   */
  protected function unknownBlock(string $entityType, string $bundle, string $blockId): string {
    $prefix = "field_block:$entityType:$bundle:";
    $error = "Block plugin '$blockId' not found.";
    foreach (preg_split('/[:.\/]+/', $blockId) as $part) {
      if ($part !== '' && $this->blockManager->hasDefinition($prefix . $part)) {
        return "$error For the field $part use $prefix$part.";
      }
    }
    return "$error A field of $entityType.$bundle is {$prefix}FIELD_NAME. For other blocks use mcp_list_available_blocks.";
  }

  /**
   * Get or create an entity view display.
   *
   * @param string $entityType
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param string $viewMode
   *   The view mode (default: 'default').
   *
   * @return \Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay|null
   *   The display entity or NULL.
   */
  protected function getOrCreateDisplay(string $entityType, string $bundle, string $viewMode = 'default') {
    $display = $this->loadDisplay($entityType, $bundle, $viewMode);
    if (!$display) {
      // A new display, not saved: the caller saves it with its change, once
      // it is allowed to. It was saved here, before the access check.
      $display = $this->entityDisplayRepository->getViewDisplay($entityType, $bundle, $viewMode);
    }
    return $display;
  }

}
