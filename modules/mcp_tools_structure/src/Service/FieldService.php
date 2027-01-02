<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Service;

use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldTypePluginManagerInterface;
use Drupal\Core\Field\FormatterPluginManager;
use Drupal\Core\Field\WidgetPluginManager;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\SummaryType;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\FieldInput;

/**
 * Service for managing fields.
 */
class FieldService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected FieldTypePluginManagerInterface $fieldTypeManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected EntityDisplayRepositoryInterface $displays,
    protected ?FormatterPluginManager $formatters = NULL,
    protected ?WidgetPluginManager $widgets = NULL,
  ) {}

  /**
   * How a field is shown in a view mode: formatter, label, order, hidden.
   *
   * No tool did it: a model could add a field but not hide its label, put
   * it first or show it another way.
   *
   * @param string $entityType
   *   The entity type, such as node.
   * @param string $bundle
   *   The bundle, such as page.
   * @param string $fieldName
   *   The field, by its name or without the field_ prefix.
   * @param string $viewMode
   *   The view mode; default for the full display.
   * @param array $settings
   *   Any of: formatter, label (above, inline, hidden, visually_hidden),
   *   weight, hidden.
   *
   * @return array
   *   Result with success status.
   */
  public function setFieldDisplay(string $entityType, string $bundle, string $fieldName, string $viewMode = 'default', array $settings = []): array {
    return $this->setComponent('view', $entityType, $bundle, $fieldName, $viewMode, $settings);
  }

  /**
   * How a field is edited in a form mode: widget, its settings, order, hidden.
   *
   * The display tool set how a field is shown; the edit form had no tool.
   *
   * @param string $entityType
   *   The entity type, such as node.
   * @param string $bundle
   *   The bundle, such as page.
   * @param string $fieldName
   *   The field, by its name or without the field_ prefix.
   * @param string $formMode
   *   The form mode; default for the edit form.
   * @param array $settings
   *   Any of: widget, settings, weight, hidden.
   *
   * @return array
   *   Result with success status.
   */
  public function setFieldWidget(string $entityType, string $bundle, string $fieldName, string $formMode = 'default', array $settings = []): array {
    return $this->setComponent('form', $entityType, $bundle, $fieldName, $formMode, $settings);
  }

  /**
   * One field's part of a view display or a form display.
   *
   * @param string $context
   *   The kind: 'view' for how it is shown, 'form' for how it is edited.
   * @param string $entityType
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param string $fieldName
   *   The field.
   * @param string $mode
   *   The view mode or form mode.
   * @param array $settings
   *   What to change.
   *
   * @return array
   *   Result with success status.
   */
  private function setComponent(string $context, string $entityType, string $bundle, string $fieldName, string $mode, array $settings): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }
    $view = $context === 'view';
    $plugin = $view ? 'formatter' : 'widget';
    $keys = $view ? ['formatter', 'settings', 'label', 'weight', 'hidden'] : ['widget', 'settings', 'weight', 'hidden'];
    $settings = array_intersect_key($settings, array_flip($keys));
    if ($settings === []) {
      return [
        'success' => FALSE,
        'error' => $view ? 'Nothing to change: give a formatter, settings, a label, a weight or hidden.' : 'Nothing to change: give a widget, settings, a weight or hidden.',
      ];
    }
    if (($noBundle = $this->noBundle($entityType, $bundle)) !== NULL) {
      return ['success' => FALSE, 'error' => $noBundle];
    }

    $definitions = $this->entityFieldManager->getFieldDefinitions($entityType, $bundle);
    $configurable = array_keys(array_filter($definitions, static fn($definition) => $definition->isDisplayConfigurable($context)));
    if (!isset($definitions[$fieldName]) && isset($definitions['field_' . $fieldName])) {
      $fieldName = 'field_' . $fieldName;
    }
    if (!isset($definitions[$fieldName])) {
      return [
        'success' => FALSE,
        'error' => "$entityType.$bundle has no field '$fieldName'. Its fields: " . implode(', ', $configurable) . '.',
      ];
    }
    if (!in_array($fieldName, $configurable, TRUE)) {
      return [
        'success' => FALSE,
        'error' => $view ? "Drupal shows $fieldName its own way: the display does not set it." : "Drupal edits $fieldName its own way: the form display does not set it.",
      ];
    }

    $labels = ['above', 'inline', 'hidden', 'visually_hidden'];
    if (isset($settings['label']) && !in_array($settings['label'], $labels, TRUE)) {
      return ['success' => FALSE, 'error' => "label is one of: " . implode(', ', $labels) . '.'];
    }
    $fieldType = $definitions[$fieldName]->getType();
    // The services file always passes both managers.
    $manager = $view ? $this->formatters : $this->widgets;
    $options = $manager?->getOptions($fieldType) ?? [];
    if (isset($settings[$plugin]) && !isset($options[$settings[$plugin]])) {
      return [
        'success' => FALSE,
        'error' => ucfirst($plugin) . " '{$settings[$plugin]}' does not fit a $fieldType field. It takes: " . implode(', ', array_keys($options)) . '.',
      ];
    }
    // A required field with no default cannot be left off the edit form:
    // the form would no longer save.
    $field = $definitions[$fieldName];
    if (!$view && !empty($settings['hidden']) && $field->isRequired() && $field->getDefaultValueLiteral() === [] && (string) $field->getDefaultValueCallback() === '') {
      return [
        'success' => FALSE,
        'error' => "$fieldName is required and has no default value: hidden from the form, the form could not be saved. Give it a default value, or make it optional, first.",
      ];
    }

    // A mode with no settings of its own uses the default ones: a change
    // there would be stored and never used.
    $display = $this->entityTypeManager->getStorage($view ? 'entity_view_display' : 'entity_form_display')->load("$entityType.$bundle.$mode");
    if ($mode !== 'default' && ($display === NULL || !$display->status())) {
      return [
        'success' => FALSE,
        'error' => $view
          ? "The $mode view mode of $entityType.$bundle has no settings of its own, so it is shown as the default display. Use view_mode default, or give $mode its own settings at Manage display first."
          : "The $mode form mode of $entityType.$bundle has no settings of its own, so it uses the default form. Use form_mode default, or give $mode its own settings at Manage form display first.",
      ];
    }
    $display ??= $view ? $this->displays->getViewDisplay($entityType, $bundle, $mode) : $this->displays->getFormDisplay($entityType, $bundle, $mode);
    if ($view && method_exists($display, 'isLayoutBuilderEnabled') && $display->isLayoutBuilderEnabled()) {
      return [
        'success' => FALSE,
        'error' => "Layout Builder is on for $entityType.$bundle, so its layout decides what is shown, not these settings. mcp_layout_get shows the layout, and the other mcp_layout_ tools change it.",
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): "administer
    // node display" or "administer node form display".
    if (($denied = EntityAccess::denied($display, 'update')) !== NULL) {
      return $denied;
    }

    if (!empty($settings['hidden'])) {
      $display->removeComponent($fieldName);
      $said = 'hidden';
    }
    else {
      $component = $display->getComponent($fieldName) ?? [];
      if (isset($settings[$plugin]) && ($component['type'] ?? NULL) !== $settings[$plugin]) {
        // Another plugin's settings do not fit this one.
        $component['type'] = $settings[$plugin];
        $component['settings'] = [];
      }
      $component['type'] ??= $this->fieldTypeManager->getDefinition($fieldType)[$view ? 'default_formatter' : 'default_widget'] ?? array_key_first($options);
      if (isset($settings['settings'])) {
        $known = $manager?->getDefaultSettings($component['type']) ?? [];
        $unknown = array_diff(array_keys((array) $settings['settings']), array_keys($known));
        if ($unknown !== []) {
          return [
            'success' => FALSE,
            'error' => "The $plugin {$component['type']} has no setting " . implode(', ', $unknown) . '. Its settings: ' . (implode(', ', array_keys($known)) ?: 'none') . '.',
          ];
        }
        $component['settings'] = (array) $settings['settings'] + ($component['settings'] ?? []);
      }
      if (isset($settings['label'])) {
        $component['label'] = $settings['label'];
      }
      if (isset($settings['weight'])) {
        $component['weight'] = (int) $settings['weight'];
      }
      $component['region'] ??= 'content';
      $display->setComponent($fieldName, $component);
      $component = $display->getComponent($fieldName);
      $said = "$plugin {$component['type']}" . ($view ? ", label {$component['label']}" : '') . ", weight {$component['weight']}";
      // What Manage display says of these settings: a setting that falls
      // back (an image style that is not there) shows here.
      $summary = array_map('strval', (array) ($display->getRenderer($fieldName)?->settingsSummary() ?? []));
      if ($summary !== []) {
        $said .= ' (' . implode('; ', array_map('strip_tags', $summary)) . ')';
      }
    }

    try {
      $display->save();
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure($view ? 'set_field_display' : 'set_field_widget', $view ? 'entity_view_display' : 'entity_form_display', "$entityType.$bundle.$mode", ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to save the display: ' . $e->getMessage()];
    }
    $this->auditLogger->logSuccess($view ? 'set_field_display' : 'set_field_widget', $view ? 'entity_view_display' : 'entity_form_display', "$entityType.$bundle.$mode", [
      'field' => $fieldName,
      'changed' => array_keys($settings),
    ]);

    // The order a reader sees, so a model need not guess it.
    $components = $display->getComponents();
    uasort($components, static fn(array $a, array $b): int => ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0));
    $order = array_keys($components);
    $component = $display->getComponent($fieldName);
    $data = [
      'entity_type' => $entityType,
      'bundle' => $bundle,
      ($view ? 'view_mode' : 'form_mode') => $mode,
      'field_name' => $fieldName,
      $plugin => (string) ($component['type'] ?? ''),
    ];
    if ($view) {
      $data['label'] = (string) ($component['label'] ?? '');
    }
    return [
      'success' => TRUE,
      'data' => $data + [
        'hidden' => $component === NULL,
        ($view ? 'shown' : 'order') => $order,
        'message' => "$fieldName on $entityType.$bundle ($mode): $said. " . ($view ? 'Shown' : 'On the form') . ', in order: ' . ($order === [] ? 'nothing' : implode(', ', $order)) . '.',
      ],
    ];
  }

  /**
   * Why there is no such bundle, or NULL when there is.
   */
  private function noBundle(string $entityType, string $bundle): ?string {
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL) {
      return "There is no entity type '$entityType'.";
    }
    $bundleType = $definition->getBundleEntityType();
    $bundles = $bundleType ? array_keys($this->entityTypeManager->getStorage($bundleType)->loadMultiple()) : [$entityType];
    if (in_array($bundle, $bundles, TRUE)) {
      return NULL;
    }
    return "$entityType has no type '$bundle'. " . ($bundles === [] ? 'It has no types yet.' : 'Its types: ' . implode(', ', $bundles) . '.');
  }

  /**
   * Get available field types.
   *
   * @return array
   *   List of field types with labels.
   */
  public function getFieldTypes(): array {
    $types = [];

    // A type this site cannot add is not offered.
    foreach (FieldInput::availableTypes($this->fieldTypeManager, $this->entityTypeManager) as $alias) {
      $config = FieldInput::TYPES[$alias];
      $definition = $this->fieldTypeManager->getDefinition($config['type'], FALSE);
      if (!$definition) {
        continue;
      }
      // Core describes some field types with a list of lines.
      $description = $definition['description'] ?? '';
      if (is_array($description)) {
        $description = implode(' ', array_map('strval', $description));
      }
      $types[] = [
        'id' => $alias,
        'drupal_type' => $config['type'],
        'label' => (string) $definition['label'],
        'description' => (string) $description,
      ];
    }

    return [
      'types' => $types,
      'total' => count($types),
    ];
  }

  /**
   * Why a field cannot go on a storage that is there, or NULL when it can.
   */
  private function storageClash(object $storage, string $type, ?string $targetType): ?string {
    $name = $storage->getName();
    $entityType = $storage->getTargetEntityTypeId();
    $bundles = implode(', ', $storage->getBundles());
    if ($storage->getType() !== $type) {
      return "The field name '$name' is a '{$storage->getType()}' field on $entityType already (on $bundles): a field of that name is that type everywhere. Use another name, or the type '{$storage->getType()}'.";
    }
    $target = $storage->getSetting('target_type');
    if ($targetType !== NULL && $target !== NULL && $target !== $targetType) {
      return "The field name '$name' refers to $target on $entityType already (on $bundles): a field of that name refers to $target everywhere. Use another name, or target_type '$target'.";
    }
    return NULL;
  }

  /**
   * Why a cardinality cannot be used, or NULL when it can (or is not given).
   *
   * A field of cardinality 0 takes no value: a model gave 0 for "as many as
   * one likes", the field was made, and the first content with a value was
   * refused with "exactly 0 elements" (framework run of 2026-11-27).
   */
  public static function cardinalityError(mixed $cardinality): ?string {
    if ($cardinality === NULL || $cardinality === '') {
      return NULL;
    }
    if (filter_var($cardinality, FILTER_VALIDATE_INT) !== FALSE && ((int) $cardinality >= 1 || (int) $cardinality === -1)) {
      return NULL;
    }
    return "cardinality is how many values the field takes: 1 or more, or -1 for no limit. "
      . var_export($cardinality, TRUE) . ' takes none. Nothing was made.';
  }

  /**
   * Add a field to an entity bundle.
   *
   * @param string $entityType
   *   Entity type ID (e.g., 'node', 'taxonomy_term', 'user').
   * @param string $bundle
   *   Bundle ID (e.g., 'article', 'tags').
   * @param string $fieldName
   *   Field machine name (will be prefixed with 'field_' if needed).
   * @param string $fieldType
   *   Field type (use aliases from getFieldTypes).
   * @param string $label
   *   Human-readable label.
   * @param array $options
   *   Additional options: required, description, cardinality, default_value,
   *   settings, target_type (for entity_reference), allowed_values (for lists).
   *
   * @return array
   *   Result with success status.
   */
  public function addField(
    string $entityType,
    string $bundle,
    string $fieldName,
    string $fieldType,
    string $label,
    array $options = [],
  ): array {
    if (!$this->accessManager->canWrite('structure')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Normalize field name.
    if (!str_starts_with($fieldName, 'field_')) {
      $fieldName = 'field_' . $fieldName;
    }

    // Validate field name.
    if (!preg_match('/^field_[a-z][a-z0-9_]*$/', $fieldName)) {
      return [
        'success' => FALSE,
        'error' => 'Invalid field name. Use lowercase letters, numbers, and underscores after "field_".',
      ];
    }

    if (strlen($fieldName) > 32) {
      return [
        'success' => FALSE,
        'error' => 'Field name must be 32 characters or less.',
      ];
    }
    if (($wrong = self::cardinalityError($options['cardinality'] ?? NULL)) !== NULL) {
      return ['success' => FALSE, 'error' => $wrong];
    }

    // Options on a type that has none were dropped without a word, and the
    // call said success. A text or a whole number with options can only be
    // meant as a list, so that is what is made. Any other type is refused.
    $typeAsked = $fieldType;
    $isList = $fieldType === 'list_string' || $fieldType === 'list_integer';
    if (!empty($options['allowed_values']) && isset(FieldInput::TYPES[$fieldType]) && !$isList) {
      if ($fieldType !== 'string' && $fieldType !== 'integer') {
        $error = "allowed_values is for list fields, and '$fieldType' is not one. Use field_type list_string for"
          . ' options that are text or list_integer for whole numbers, or leave allowed_values out.';
        return ['success' => FALSE, 'error' => $error];
      }
      $fieldType = $fieldType === 'integer' ? 'list_integer' : 'list_string';
    }

    // Drupal 11.5 moved text_with_summary to the module of that name (12
    // has no other). Where the site does not have it, a long formatted
    // text is the nearest type, and the answer says so.
    $noSummaryType = $fieldType === 'text_with_summary' && !SummaryType::usable($this->fieldTypeManager);
    if ($noSummaryType) {
      $fieldType = 'text_long';
    }

    // Check field type.
    if (!isset(FieldInput::TYPES[$fieldType])) {
      return [
        'success' => FALSE,
        'error' => "Unknown field type '$fieldType'. Use mcp_structure_list_field_types to see available types.",
        'available_types' => array_column($this->getFieldTypes()['types'], 'id'),
      ];
    }

    if (!in_array($fieldType, FieldInput::availableTypes($this->fieldTypeManager, $this->entityTypeManager), TRUE)) {
      return [
        'success' => FALSE,
        'error' => "Field type '$fieldType' is not available on this site: the module that provides it is not enabled. Use mcp_structure_list_field_types to see available types.",
        'available_types' => array_column($this->getFieldTypes()['types'], 'id'),
      ];
    }

    $typeConfig = FieldInput::TYPES[$fieldType];

    // The options of a list, read before anything is made.
    $allowedValues = NULL;
    if (in_array($typeConfig['type'], ['list_string', 'list_integer'], TRUE) && isset($options['allowed_values'])) {
      try {
        $allowedValues = FieldInput::allowedValues($options['allowed_values']);
      }
      catch (\InvalidArgumentException $e) {
        return ['success' => FALSE, 'error' => $e->getMessage()];
      }
    }

    // The bundles a reference may point to, read before anything is made.
    $targetBundles = [];
    $targetType = FieldInput::referenceTarget($typeConfig, $options['target_type'] ?? NULL);
    if ($targetType !== NULL) {
      try {
        $targetBundles = FieldInput::targetBundles($options['target_bundles'] ?? NULL, $targetType, $this->entityTypeManager);
      }
      catch (\InvalidArgumentException $e) {
        return ['success' => FALSE, 'error' => $e->getMessage()];
      }
    }

    // A bundle's own entity type ("node_type") given for what it bundles.
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition !== NULL && ($of = $definition->getBundleOf())) {
      return [
        'success' => FALSE,
        'error' => "'$entityType' takes no fields: it is what makes the bundles of '$of'. Use entity_type '$of' and bundle '$bundle'.",
      ];
    }
    // Check if bundle exists. Drupal gives the base fields of any bundle
    // name, so the bundle itself is looked for.
    $bundleType = $definition?->getBundleEntityType();
    if ($bundleType) {
      $bundles = array_keys($this->entityTypeManager->getStorage($bundleType)->loadMultiple());
      if (!in_array($bundle, array_map('strval', $bundles), TRUE)) {
        $more = count($bundles) - 20;
        return [
          'success' => FALSE,
          'error' => "Bundle '$bundle' does not exist for entity type '$entityType'. It has: "
            . ($bundles === [] ? 'none yet' : implode(', ', array_slice($bundles, 0, 20))) . ($more > 0 ? " and $more more" : '') . '.',
        ];
      }
    }
    $bundleInfo = $this->entityFieldManager->getFieldDefinitions($entityType, $bundle);
    if (empty($bundleInfo)) {
      return [
        'success' => FALSE,
        'error' => "Bundle '$bundle' does not exist for entity type '$entityType'.",
      ];
    }

    // Check if field already exists on this bundle.
    if (isset($bundleInfo[$fieldName])) {
      return [
        'success' => FALSE,
        'error' => "Field '$fieldName' already exists on $entityType.$bundle.",
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::permissionDenied("administer $entityType fields", "add a field to $entityType")) !== NULL) {
      return $denied;
    }

    try {
      // Check if field storage exists (might be used on other bundles).
      $fieldStorageId = "$entityType.$fieldName";
      $fieldStorage = $this->entityTypeManager
        ->getStorage('field_storage_config')
        ->load($fieldStorageId);

      // One name is one storage per entity type, and the storage holds the
      // type: a field asked for as another type would get the old one.
      if ($fieldStorage) {
        $given = $typeConfig['target_type'] ?? (is_string($options['target_type'] ?? NULL) && $options['target_type'] !== '' ? $options['target_type'] : NULL);
        if (($clash = $this->storageClash($fieldStorage, $typeConfig['type'], $given)) !== NULL) {
          return ['success' => FALSE, 'error' => $clash];
        }
        // With no target given, a reference of that name points where its
        // storage points, not to the default (node).
        $stored = $fieldStorage->getSetting('target_type');
        if ($targetType !== NULL && is_string($stored) && $stored !== $targetType) {
          $targetType = $stored;
          $targetBundles = FieldInput::targetBundles($options['target_bundles'] ?? NULL, $targetType, $this->entityTypeManager);
        }
      }

      if (!$fieldStorage) {
        // Create field storage.
        $storageSettings = array_merge(
          $typeConfig['storage_settings'],
          $options['storage_settings'] ?? []
        );

        // Handle entity reference target type.
        if ($targetType !== NULL) {
          $storageSettings['target_type'] = $targetType;
        }

        // Handle list allowed values.
        if ($allowedValues !== NULL) {
          $storageSettings['allowed_values'] = $allowedValues;
        }

        $fieldStorage = $this->entityTypeManager->getStorage('field_storage_config')->create([
          'field_name' => $fieldName,
          'entity_type' => $entityType,
          'type' => $typeConfig['type'],
          'cardinality' => $options['cardinality'] ?? $typeConfig['cardinality'] ?? 1,
          'settings' => $storageSettings,
        ]);
        $fieldStorage->save();
      }

      // Create field instance.
      $fieldSettings = $options['settings'] ?? [];

      // Handle entity reference handler settings.
      if ($targetType !== NULL) {
        $fieldSettings['handler'] = 'default:' . $targetType;
        if ($targetBundles !== []) {
          $fieldSettings['handler_settings']['target_bundles'] = $targetBundles;
        }
      }

      $field = $this->entityTypeManager->getStorage('field_config')->create([
        'field_storage' => $fieldStorage,
        'bundle' => $bundle,
        'label' => $label,
        'required' => $options['required'] ?? FALSE,
        'description' => $options['description'] ?? '',
        'default_value' => $options['default_value'] ?? [],
        'settings' => $fieldSettings,
      ]);
      $field->save();

      // The default displays, made when there are none.
      $this->displays->getFormDisplay($entityType, $bundle)
        ->setComponent($fieldName, ['type' => $typeConfig['widget'], 'settings' => $options['widget_settings'] ?? []])
        ->save();
      $this->displays->getViewDisplay($entityType, $bundle)
        ->setComponent($fieldName, [
          'type' => $typeConfig['formatter'],
          'settings' => $options['formatter_settings'] ?? [],
          'label' => 'above',
        ])
        ->save();

      $this->auditLogger->logSuccess('add_field', 'field_config', "$entityType.$bundle.$fieldName", [
        'field_type' => $fieldType,
        'label' => $label,
      ]);

      $message = "Field '$label' ($fieldName) added to $entityType.$bundle.";
      if ($fieldType !== $typeAsked) {
        $message .= " It is a $fieldType field, not $typeAsked, because "
          . ($noSummaryType ? 'this site has no text_with_summary type to build on (Drupal 11.5 moved it to a module of that name, which is not enabled here).' : 'allowed_values were given.');
      }

      return [
        'success' => TRUE,
        'data' => [
          'field_name' => $fieldName,
          'entity_type' => $entityType,
          'bundle' => $bundle,
          'field_type' => $fieldType,
          'message' => $message,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('add_field', 'field_config', "$entityType.$bundle.$fieldName", [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to create field: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Delete a field from a bundle.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param string $bundle
   *   Bundle ID.
   * @param string $fieldName
   *   Field machine name.
   *
   * @return array
   *   Result with success status.
   */
  public function deleteField(string $entityType, string $bundle, string $fieldName): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Normalize field name.
    if (!str_starts_with($fieldName, 'field_')) {
      $fieldName = 'field_' . $fieldName;
    }

    $fieldConfigId = "$entityType.$bundle.$fieldName";
    $field = $this->entityTypeManager
      ->getStorage('field_config')
      ->load($fieldConfigId);

    if (!$field) {
      return [
        'success' => FALSE,
        'error' => "Field '$fieldName' not found on $entityType.$bundle. Use mcp_structure_get_content_type to see available fields.",
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): before any
    // count, which a refused caller is not told.
    if (($denied = EntityAccess::denied($field, 'delete')) !== NULL) {
      return $denied;
    }

    if (($refusal = ContentAtStake::refusal($this->accessManager, ContentAtStake::count($this->entityTypeManager, $field), 'items with a value in this field')) !== NULL) {
      return $refusal;
    }

    try {
      $label = $field->label();
      // What Drupal deletes or changes with the field beyond its place in
      // the displays: a view that shows or filters by it. Asked before the
      // delete.
      $dependents = ConfigDependents::of($field);
      $field->delete();

      $this->auditLogger->logSuccess('delete_field', 'field_config', $fieldConfigId, [
        'label' => $label,
      ] + ConfigDependents::names($dependents));

      return [
        'success' => TRUE,
        'data' => [
          'field_name' => $fieldName,
          'message' => "Field '$label' ($fieldName) deleted from $entityType.$bundle." . ConfigDependents::after($dependents),
        ] + ConfigDependents::names($dependents),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_field', 'field_config', $fieldConfigId, [
        'error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to delete field: ' . $e->getMessage(),
      ];
    }
  }

}
