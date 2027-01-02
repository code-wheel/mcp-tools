<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_field_group\Service;

use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\Display\EntityDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field_group\FieldGroupFormatterPluginManager;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\EntityAccess;

/**
 * The field groups of a form display or a view display.
 *
 * Field Group keeps each group as a third-party setting of the display: its
 * label, format (details, fieldset, tabs, tab, ...), the fields and groups
 * it holds, the group it is in, its region and its weight. These write the
 * same settings Field Group's own Manage form display writes, and every
 * rule is checked on the groups as they would be after the change.
 */
final class FieldGroupService {

  /**
   * A CSS class name or an HTML id, as Field Group's form takes them.
   */
  private const NAME = '/^-?[_a-zA-Z][_a-zA-Z0-9-]*$/';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityDisplayRepositoryInterface $displays,
    private readonly FieldGroupFormatterPluginManager $formatters,
    private readonly TypedConfigManagerInterface $typedConfig,
    private readonly AccessManager $accessManager,
    private readonly AuditLogger $auditLogger,
  ) {}

  /**
   * The groups of a display, and the fields that are in none.
   *
   * @param string $entityType
   *   The entity type, such as node.
   * @param string $bundle
   *   The bundle, such as article.
   * @param string $context
   *   The context: 'form' for the edit form, 'view' for how it is shown.
   * @param string $mode
   *   The form mode or view mode.
   *
   * @return array<string, mixed>
   *   The result.
   */
  public function listGroups(string $entityType, string $bundle, string $context, string $mode = 'default'): array {
    $display = $this->display($entityType, $bundle, $context, $mode);
    if (is_string($display)) {
      return ['success' => FALSE, 'error' => $display];
    }
    // As the page that shows them, and as a change of them asks.
    if (($denied = EntityAccess::denied($display, 'update')) !== NULL) {
      return $denied;
    }
    $groups = $this->groups($display);
    $ungrouped = array_values(array_diff(array_keys($display->getComponents()), $this->allChildren($groups)));
    $rows = [];
    $hidden = [];
    foreach ($groups as $name => $group) {
      $rows[] = [
        'name' => $name,
        'label' => (string) ($group['label'] ?? ''),
        'format_type' => (string) ($group['format_type'] ?? ''),
        'parent' => (string) ($group['parent_name'] ?? ''),
        'children' => array_values((array) ($group['children'] ?? [])),
        'region' => (string) ($group['region'] ?? 'content'),
        'weight' => (int) ($group['weight'] ?? 0),
        'format_settings' => (array) ($group['format_settings'] ?? []),
      ];
      if (($group['region'] ?? 'content') === 'hidden') {
        $hidden[] = $name;
      }
    }
    $message = sprintf(
      '%s.%s (%s %s): %s. Not in a group: %s.',
      $entityType,
      $bundle,
      $context,
      $mode,
      $rows === [] ? 'no groups' : count($rows) . ' groups (' . implode(', ', array_keys($groups)) . ')',
      $ungrouped === [] ? 'nothing' : implode(', ', $ungrouped),
    );
    if ($hidden !== []) {
      $message .= sprintf(' Hidden (in no region, so not shown; their fields show without them): %s.', implode(', ', $hidden));
    }
    return [
      'success' => TRUE,
      'data' => [
        'groups' => $rows,
        'ungrouped' => $ungrouped,
        'message' => $message,
      ],
    ];
  }

  /**
   * Makes a group, or changes one.
   *
   * @param string $entityType
   *   The entity type, such as node.
   * @param string $bundle
   *   The bundle, such as article.
   * @param string $context
   *   The context: 'form' or 'view'.
   * @param string $mode
   *   The form mode or view mode.
   * @param string $name
   *   The group's machine name; "group_" is put in front when it is not.
   * @param array<string, mixed> $settings
   *   Any of: label, format_type, children, parent, weight, format_settings.
   *
   * @return array<string, mixed>
   *   The result.
   */
  public function setGroup(string $entityType, string $bundle, string $context, string $mode, string $name, array $settings): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }
    $refuse = static fn (string $why): array => ['success' => FALSE, 'error' => $why . ' Nothing was changed.'];
    $name = strtolower(trim($name));
    if (!str_starts_with($name, 'group_')) {
      $name = 'group_' . $name;
    }
    if (!preg_match('/^group_[a-z0-9_]+$/', $name) || strlen($name) > 32) {
      return $refuse(sprintf("'%s' is not a group's machine name: lower case letters, digits and underscores, starting with group_, at most 32 characters.", $name));
    }
    $display = $this->display($entityType, $bundle, $context, $mode);
    if (is_string($display)) {
      return $refuse($display);
    }
    // Drupal's access, as on the site (EntityAccess): "administer node
    // form display" or "administer node display".
    if (($denied = EntityAccess::denied($display, 'update')) !== NULL) {
      return $denied;
    }

    $before = $this->groups($display);
    $groups = $before;
    $fields = array_keys($display->getComponents());
    $new = !isset($groups[$name]);
    $group = $groups[$name] ?? [
      'children' => [],
      'label' => ucfirst(str_replace('_', ' ', substr($name, 6))),
      'parent_name' => '',
      'region' => '',
      'weight' => 0,
      'format_type' => 'details',
      'format_settings' => [],
    ];
    foreach (['label', 'weight'] as $key) {
      if (isset($settings[$key])) {
        $group[$key] = $key === 'weight' ? (int) $settings[$key] : (string) $settings[$key];
      }
    }

    // The format, among those that fit the context. On a change of format,
    // the settings both formats have are kept, as Field Group's form does.
    $formats = [];
    foreach ($this->formatters->getDefinitions() as $id => $definition) {
      if (in_array($context, (array) ($definition['supported_contexts'] ?? []), TRUE)) {
        $formats[] = $id;
      }
    }
    $oldFormat = (string) $group['format_type'];
    if (isset($settings['format_type'])) {
      $format = (string) $settings['format_type'];
      if (!in_array($format, $formats, TRUE)) {
        return $refuse(sprintf("There is no group format '%s' for a %s. The formats: %s.", $format, $context === 'form' ? 'form' : 'display', implode(', ', $formats)));
      }
      $group['format_type'] = $format;
    }
    $allowed = $this->settingTypes($group['format_type'], $context);
    $kept = array_intersect_key((array) $group['format_settings'], $allowed);
    $given = [];
    foreach ((array) ($settings['format_settings'] ?? []) as $key => $value) {
      if (!isset($allowed[$key])) {
        return $refuse(sprintf('The format %s has no setting %s. Its settings: %s.', $group['format_type'], $key, implode(', ', array_keys($allowed))));
      }
      $value = $this->settingValue((string) $key, $value, $allowed[$key]);
      if (is_string($value) && str_starts_with($value, "\0")) {
        return $refuse(substr($value, 1));
      }
      $given[$key] = $value;
    }
    $defaults = array_intersect_key((array) ($this->formatters->getDefaultSettings($group['format_type'], $context) ?? []), $allowed);
    $group['format_settings'] = $given + $kept + $defaults;

    // The fields and groups it holds: each on this display, and in one
    // group only.
    $moved = [];
    if (isset($settings['children'])) {
      $children = [];
      foreach ((array) $settings['children'] as $child) {
        $child = $this->childName((string) $child, $fields, $groups);
        if (str_starts_with($child, "\0")) {
          return $refuse(substr($child, 1));
        }
        if ($child === $name) {
          return $refuse(sprintf('%s cannot hold itself.', $name));
        }
        if (!in_array($child, $fields, TRUE) && !isset($groups[$child])) {
          return $refuse(sprintf(
            "'%s' is not on this %s: a field hidden there is grouped once it is shown (mcp_structure_set_field_%s). On it: %s.%s",
            $child,
            $context === 'form' ? 'form' : 'display',
            $context === 'form' ? 'widget' : 'display',
            implode(', ', $fields) ?: 'nothing',
            $groups === [] ? '' : ' Its groups: ' . implode(', ', array_keys($groups)) . '.',
          ));
        }
        $children[] = $child;
      }
      $children = array_values(array_unique($children));
      // A group that leaves this one is in no group now, not still in this
      // one by its own record.
      foreach (array_diff((array) $group['children'], $children) as $left) {
        if (isset($groups[$left]) && ($groups[$left]['parent_name'] ?? '') === $name) {
          $groups[$left]['parent_name'] = '';
        }
      }
      $group['children'] = $children;
    }
    $parentChanged = FALSE;
    if (array_key_exists('parent', $settings)) {
      $parent = trim((string) $settings['parent']);
      if ($parent !== '' && !isset($groups[$parent]) && isset($groups['group_' . $parent])) {
        $parent = 'group_' . $parent;
      }
      if ($parent !== '' && !isset($groups[$parent])) {
        return $refuse(sprintf("There is no group '%s' here. Its groups: %s.", $parent, implode(', ', array_keys($groups)) ?: 'none'));
      }
      if ($parent === $name) {
        return $refuse(sprintf('%s cannot go in itself.', $name));
      }
      $parentChanged = $parent !== (string) $group['parent_name'];
      $group['parent_name'] = $parent;
    }

    // Its region: a new group's is where the fields it holds are (content,
    // or a layout's region); a group's own region is kept.
    if ($group['region'] === '') {
      $group['region'] = 'content';
      foreach ($group['children'] as $child) {
        if (($region = $display->getComponent($child)['region'] ?? NULL) !== NULL) {
          $group['region'] = (string) $region;
          break;
        }
      }
    }

    // The groups as they would be: each field or group held by one group,
    // the group by its parent alone.
    $groups[$name] = $group;
    foreach ($group['children'] as $child) {
      foreach ($groups as $other => $data) {
        if ($other !== $name && in_array($child, (array) ($data['children'] ?? []), TRUE)) {
          $groups[$other]['children'] = array_values(array_diff((array) $data['children'], [$child]));
          $moved[$child] = $other;
        }
      }
      if (isset($groups[$child])) {
        $groups[$child]['parent_name'] = $name;
      }
    }
    foreach ($groups as $other => $data) {
      if ($other === $name) {
        continue;
      }
      $holds = in_array($name, (array) ($data['children'] ?? []), TRUE);
      if ($other === $group['parent_name'] && !$holds) {
        $groups[$other]['children'][] = $name;
      }
      elseif ($other !== $group['parent_name'] && $holds) {
        $groups[$other]['children'] = array_values(array_diff((array) $data['children'], [$name]));
      }
    }

    // No group in itself, at any depth.
    if (($cycle = $this->cycle($groups)) !== NULL) {
      return $refuse(sprintf('That would put a group inside itself: %s. A group cannot hold the group it is in.', implode(' holds ', $cycle)));
    }

    // Tabs hold tab groups, and a tab goes in tabs: held where this call
    // makes or moves one, not for an edit that leaves them as they were.
    $touched = isset($settings['format_type']) || isset($settings['children']) || $parentChanged || $new;
    if ($touched) {
      if ($group['format_type'] === 'tab' && ($groups[$group['parent_name']]['format_type'] ?? '') !== 'tabs') {
        return $refuse(sprintf('A tab goes in a group of format tabs: give parent, a tabs group%s.', $this->ofFormat($groups, 'tabs')));
      }
      if ($group['format_type'] === 'tabs') {
        foreach ($group['children'] as $child) {
          if (($groups[$child]['format_type'] ?? '') !== 'tab') {
            return $refuse(sprintf('A tabs group holds tab groups, not %s: make a group of format tab with parent %s, and put %s in it.', $child, $name, $child));
          }
        }
      }
      if ($group['parent_name'] !== '' && ($groups[$group['parent_name']]['format_type'] ?? '') === 'tabs' && $group['format_type'] !== 'tab') {
        return $refuse(sprintf('%s holds tab groups only; %s is a %s. Make it a tab, or put it in one of its tabs.', $group['parent_name'], $name, $group['format_type']));
      }
      if ($oldFormat === 'tabs' && $group['format_type'] !== 'tabs' && array_filter($group['children'], static fn ($child): bool => ($groups[$child]['format_type'] ?? '') === 'tab') !== []) {
        return $refuse(sprintf('%s holds tab groups, which need a group of format tabs: move them first, or keep it tabs.', $name));
      }
    }

    foreach ($groups as $groupName => $data) {
      if ($data !== ($before[$groupName] ?? NULL)) {
        $display->setThirdPartySetting('field_group', $groupName, $data);
      }
    }
    try {
      $display->save();
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('set_field_group', $display->getEntityTypeId(), (string) $display->id(), ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to save the display: ' . $e->getMessage()];
    }
    $this->auditLogger->logSuccess('set_field_group', $display->getEntityTypeId(), (string) $display->id(), [
      'group' => $name,
      'changed' => array_keys($settings),
    ]);

    $said = sprintf(
      '%s %s on %s.%s (%s %s): %s "%s", holding %s%s.',
      $new ? 'Made' : 'Changed',
      $name,
      $entityType,
      $bundle,
      $context,
      $mode,
      $group['format_type'],
      $group['label'],
      $group['children'] === [] ? 'nothing yet' : implode(', ', $group['children']),
      $group['parent_name'] === '' ? '' : ', in ' . $group['parent_name'],
    );
    foreach ($moved as $child => $from) {
      $said .= sprintf(' %s left %s.', $child, $from);
    }
    if ($group['region'] === 'hidden') {
      $said .= ' It is hidden (in no region), so it is not shown and its fields show without it; Manage form display places it.';
    }
    return [
      'success' => TRUE,
      'data' => [
        'group' => $name,
        'label' => $group['label'],
        'format_type' => $group['format_type'],
        'children' => $group['children'],
        'parent' => $group['parent_name'],
        'groups' => array_keys($groups),
        'message' => $said,
      ],
    ];
  }

  /**
   * The settings a format has, with their types.
   *
   * Its defaults and what Field Group's config schema names for it (the
   * base settings among them: classes, id, show_empty_fields, ...), as
   * Field Group's form offers them. Not the label: it is the group's.
   *
   * @return array<string, string>
   *   The type of each setting, by name: boolean, integer or string.
   */
  private function settingTypes(string $format, string $context): array {
    $types = [];
    foreach ((array) ($this->formatters->getDefaultSettings($format, $context) ?? []) as $key => $default) {
      $types[$key] = is_bool($default) ? 'boolean' : (is_int($default) ? 'integer' : 'string');
    }
    $definition = $this->typedConfig->getDefinition('field_group.field_group_formatter_plugin.' . $format);
    foreach ((array) ($definition['mapping'] ?? []) as $key => $item) {
      $type = (string) ($item['type'] ?? 'string');
      $types[$key] = $type === 'boolean' ? 'boolean' : ($type === 'integer' ? 'integer' : 'string');
    }
    unset($types['label']);
    return $types;
  }

  /**
   * A setting's value in its type, or "\0" and why it does not fit.
   */
  private function settingValue(string $key, mixed $value, string $type): mixed {
    if ($type === 'boolean') {
      if (is_bool($value) || $value === 0 || $value === 1) {
        return (bool) $value;
      }
      $word = is_string($value) ? strtolower(trim($value)) : NULL;
      return match ($word) {
        'true', '1' => TRUE,
        'false', '0' => FALSE,
        default => "\0" . sprintf('%s is true or false.', $key),
      };
    }
    if ($type === 'integer') {
      return is_numeric($value) && (int) $value == $value ? (int) $value : "\0" . sprintf('%s is a whole number.', $key);
    }
    if (!is_scalar($value)) {
      return "\0" . sprintf('%s is text.', $key);
    }
    $value = trim((string) $value);
    // The attributes as Field Group reads them: name="value" pairs. It
    // prints any name, an event handler too. data-hx-* is htmx, which
    // Drupal core brings: it loads and runs things as a handler does.
    if ($key === 'attributes' && $value !== '') {
      if (!preg_match('/^(?:[^\s="]+="[^"]+"(?:\s+|$))+$/', $value)) {
        return "\0" . 'attributes are name="value" pairs, each value in double quotes and not empty.';
      }
      preg_match_all('/([^\s=]+)="[^"]+"/', $value, $pairs);
      $bad = preg_grep('/^(?:class|id|role|title|lang|dir|aria-[a-z0-9_.-]+|data-(?!hx-)[a-z0-9_.-]+)$/i', $pairs[1], PREG_GREP_INVERT);
      if ($bad !== []) {
        return "\0" . sprintf('The attribute %s is not set via MCP. Only class, id, role, title, lang, dir, aria-* and data-* are.', implode(', ', $bad));
      }
    }
    // The tag names: not one that runs or loads what it holds.
    $loads = [
      'script', 'style', 'iframe', 'frame', 'object', 'embed', 'applet',
      'base', 'meta', 'link',
    ];
    if (in_array($key, ['element', 'label_element'], TRUE) && $value !== ''
      && (!preg_match('/^[a-z][a-z0-9-]*$/i', $value) || in_array(strtolower($value), $loads, TRUE))) {
      return "\0" . sprintf("'%s' is not an HTML element %s takes via MCP, such as div, section or h3.", $value, $key);
    }
    if ($key === 'id' && $value !== '' && !preg_match(self::NAME, $value)) {
      return "\0" . sprintf("id '%s' is not an HTML id: a letter first, then letters, digits, - and _.", $value);
    }
    if (in_array($key, ['classes', 'label_element_classes'], TRUE)) {
      foreach (preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY) as $class) {
        if (!preg_match(self::NAME, $class)) {
          return "\0" . sprintf("'%s' in %s is not a CSS class name.", $class, $key);
        }
      }
    }
    return $value;
  }

  /**
   * The name a child was given, as a field or a group of this display.
   *
   * "seo_title" for field_seo_title, "seo" for group_seo, unless it could
   * be either; then "\0" and why.
   */
  private function childName(string $child, array $fields, array $groups): string {
    if (in_array($child, $fields, TRUE) || isset($groups[$child])) {
      return $child;
    }
    $field = in_array('field_' . $child, $fields, TRUE) ? 'field_' . $child : NULL;
    $group = isset($groups['group_' . $child]) ? 'group_' . $child : NULL;
    if ($field !== NULL && $group !== NULL) {
      return "\0" . sprintf("'%s' could be the field %s or the group %s: give the whole name.", $child, $field, $group);
    }
    return $field ?? $group ?? $child;
  }

  /**
   * A chain of groups that ends where it starts, or NULL.
   *
   * @return string[]|null
   *   The names, the first again at the end.
   */
  private function cycle(array $groups): ?array {
    foreach (array_keys($groups) as $start) {
      $path = [$start];
      $at = $start;
      while (($parent = (string) ($groups[$at]['parent_name'] ?? '')) !== '' && isset($groups[$parent])) {
        if (in_array($parent, $path, TRUE)) {
          return array_merge(array_slice($path, array_search($parent, $path, TRUE)), [$parent]);
        }
        $path[] = $parent;
        $at = $parent;
      }
    }
    // By what each holds too: a group listed in a group it holds.
    foreach (array_keys($groups) as $start) {
      $stack = [[$start, [$start]]];
      while ($stack !== []) {
        [$at, $path] = array_pop($stack);
        foreach ((array) ($groups[$at]['children'] ?? []) as $child) {
          if (!isset($groups[$child])) {
            continue;
          }
          if (in_array($child, $path, TRUE)) {
            return array_merge(array_slice($path, array_search($child, $path, TRUE)), [$child]);
          }
          $stack[] = [$child, array_merge($path, [$child])];
        }
      }
    }
    return NULL;
  }

  /**
   * The display, or why there is none to use.
   *
   * Read without config overrides, as Field Group saves it: a translated
   * label is not written into the site's own settings.
   */
  private function display(string $entityType, string $bundle, string $context, string $mode): EntityDisplayInterface|string {
    if (!in_array($context, ['form', 'view'], TRUE)) {
      return "context is form (the edit form) or view (how it is shown), not '$context'.";
    }
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL) {
      return "There is no entity type '$entityType'.";
    }
    $bundleType = $definition->getBundleEntityType();
    $bundles = $bundleType ? array_keys($this->entityTypeManager->getStorage($bundleType)->loadMultiple()) : [$entityType];
    if (!in_array($bundle, $bundles, TRUE)) {
      return "$entityType has no type '$bundle'. " . ($bundles === [] ? 'It has no types yet.' : 'Its types: ' . implode(', ', $bundles) . '.');
    }
    $view = $context === 'view';
    $storage = $this->entityTypeManager->getStorage($view ? 'entity_view_display' : 'entity_form_display');
    $id = "$entityType.$bundle.$mode";
    $display = $storage instanceof ConfigEntityStorageInterface ? $storage->loadOverrideFree($id) : $storage->load($id);
    // A mode with no settings of its own uses the default ones: a group
    // there would be stored and never used.
    if ($mode !== 'default' && ($display === NULL || !$display->status())) {
      return $view
        ? "The $mode view mode of $entityType.$bundle has no settings of its own, so it is shown as the default display. Use mode default, or give $mode its own settings at Manage display first."
        : "The $mode form mode of $entityType.$bundle has no settings of its own, so it uses the default form. Use mode default, or give $mode its own settings at Manage form display first.";
    }
    $display ??= $view ? $this->displays->getViewDisplay($entityType, $bundle, $mode) : $this->displays->getFormDisplay($entityType, $bundle, $mode);
    if ($view && method_exists($display, 'isLayoutBuilderEnabled') && $display->isLayoutBuilderEnabled()) {
      return "Layout Builder is on for $entityType.$bundle, so its layout decides what is shown, and field groups are not used. mcp_layout_get shows the layout.";
    }
    return $display;
  }

  /**
   * The groups of a display, by name, lightest first.
   *
   * @return array<string, array<string, mixed>>
   *   Field Group's settings for each.
   */
  private function groups(EntityDisplayInterface $display): array {
    $groups = (array) $display->getThirdPartySettings('field_group');
    uasort($groups, static fn ($a, $b): int => ((int) ($a['weight'] ?? 0)) <=> ((int) ($b['weight'] ?? 0)));
    return $groups;
  }

  /**
   * Every name some group holds.
   *
   * @return string[]
   *   The names.
   */
  private function allChildren(array $groups): array {
    $all = [];
    foreach ($groups as $group) {
      $all = array_merge($all, (array) ($group['children'] ?? []));
    }
    return $all;
  }

  /**
   * The groups of a format, as a clause, or nothing.
   */
  private function ofFormat(array $groups, string $format): string {
    $names = array_keys(array_filter($groups, static fn ($group): bool => ($group['format_type'] ?? '') === $format));
    return $names === [] ? ' (there is none yet: make one first)' : ' (here: ' . implode(', ', $names) . ')';
  }

}
