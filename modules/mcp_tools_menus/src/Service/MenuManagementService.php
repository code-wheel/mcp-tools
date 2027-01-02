<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_menus\Service;

use Drupal\mcp_tools\Service\FieldValue;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\MenuLinkManagerInterface;
use Drupal\Core\Url;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\LinkTarget;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;

/**
 * Service for menu management operations (create, update, delete).
 *
 * This service handles write operations for menus and menu links.
 * For read-only operations, see \Drupal\mcp_tools\Service\MenuService.
 */
class MenuManagementService {

  /**
   * System menus that cannot be deleted.
   */
  protected const PROTECTED_MENUS = ['admin', 'tools', 'account', 'main', 'footer'];

  /**
   * Allowed URI schemes for menu links.
   *
   * SECURITY: Restricting schemes prevents XSS via javascript: URIs,
   * data exfiltration via data: URIs, and other protocol-based attacks.
   */
  protected const ALLOWED_URI_SCHEMES = [
  // Drupal internal paths.
    'internal',
  // Entity references (entity:node/1)
    'entity',
  // External HTTP links.
    'http',
  // External HTTPS links.
    'https',
  // Base path references.
    'base',
  // Drupal route references.
    'route',
  ];

  /**
   * Blocked URI patterns (security).
   */
  protected const BLOCKED_URI_PATTERNS = [
  // XSS vector.
    '/^javascript:/i',
  // Data URI (potential XSS)
    '/^data:/i',
  // VBScript (IE XSS)
    '/^vbscript:/i',
  // Local file access.
    '/^file:/i',
  // FTP (usually not needed)
    '/^ftp:/i',
  // Email links (use dedicated field types)
    '/^mailto:/i',
  // Phone links (use dedicated field types)
    '/^tel:/i',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected MenuLinkManagerInterface $menuLinkManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ?LinkTarget $linkTarget = NULL,
  ) {}

  /**
   * Create a new menu.
   *
   * @param string $id
   *   Machine name.
   * @param string $label
   *   Human-readable name.
   * @param string $description
   *   Optional description.
   *
   * @return array
   *   Result with success status.
   */
  public function createMenu(string $id, string $label, string $description = ''): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Validate machine name.
    if (!preg_match('/^[a-z][a-z0-9_-]*$/', $id)) {
      return [
        'success' => FALSE,
        'error' => 'Invalid machine name. Use lowercase letters, numbers, underscores, and hyphens.',
      ];
    }

    if (strlen($id) > 32) {
      return [
        'success' => FALSE,
        'error' => 'Machine name must be 32 characters or less.',
      ];
    }

    // Check if menu exists.
    $existing = $this->entityTypeManager->getStorage('menu')->load($id);
    if ($existing) {
      return [
        'success' => FALSE,
        'error' => "Menu '$id' already exists.",
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('menu')) !== NULL) {
      return $denied;
    }

    try {
      $menu = Menu::create([
        'id' => $id,
        'label' => $label,
        'description' => $description,
      ]);
      $menu->save();

      $this->auditLogger->logSuccess('create_menu', 'menu', $id, [
        'label' => $label,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'label' => $label,
          // The block to show it with: a model took it that custom menus
          // have none (framework run of 2026-11-27).
          'block_plugin_id' => "system_menu_block:$id",
          'message' => "Menu '$label' ($id) created successfully. Show it with mcp_place_block, plugin_id system_menu_block:$id.",
          'admin_path' => "/admin/structure/menu/manage/$id",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_menu', 'menu', $id, ['error' => $e->getMessage()]);
      return [
        'success' => FALSE,
        'error' => 'Failed to create menu: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Delete a menu.
   *
   * @param string $id
   *   Menu machine name.
   *
   * @return array
   *   Result with success status.
   */
  public function deleteMenu(string $id): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Protect system menus.
    if (in_array($id, self::PROTECTED_MENUS)) {
      return [
        'success' => FALSE,
        'error' => "Cannot delete system menu '$id'. Protected menus: " . implode(', ', self::PROTECTED_MENUS),
      ];
    }

    $menu = $this->entityTypeManager->getStorage('menu')->load($id);

    if (!$menu) {
      return [
        'success' => FALSE,
        'error' => "Menu '$id' not found. Use mcp_tools_get_menus to see available menus.",
      ];
    }
    // Drupal's access, as on the site itself (EntityAccess): before any
    // count, which a refused caller is not told.
    if (($denied = EntityAccess::denied($menu, 'delete')) !== NULL) {
      return $denied;
    }

    if (($refusal = ContentAtStake::refusal($this->accessManager, ContentAtStake::count($this->entityTypeManager, $menu), 'menu links')) !== NULL) {
      return $refusal;
    }

    try {
      $label = $menu->label();
      // What Drupal deletes with the menu: the blocks that show it, and
      // whatever else depends on it. Asked before the delete.
      $dependents = ConfigDependents::of($menu);
      $menu->delete();

      $this->auditLogger->logSuccess('delete_menu', 'menu', $id, [
        'label' => $label,
      ] + ConfigDependents::names($dependents));

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'message' => "Menu '$label' ($id) deleted successfully." . ConfigDependents::after($dependents),
        ] + ConfigDependents::names($dependents),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_menu', 'menu', $id, ['error' => $e->getMessage()]);
      return [
        'success' => FALSE,
        'error' => 'Failed to delete menu: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Add a link to a menu.
   *
   * @param string $menuName
   *   Menu machine name.
   * @param string $title
   *   Link title.
   * @param string $uri
   *   Link URI (internal path like /node/1 or external URL).
   * @param array $options
   *   Optional: weight, parent, expanded, description.
   *
   * @return array
   *   Result with success status.
   */
  public function addMenuLink(string $menuName, string $title, string $uri, array $options = []): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Verify menu exists.
    $menu = $this->entityTypeManager->getStorage('menu')->load($menuName);
    if (!$menu) {
      return [
        'success' => FALSE,
        'error' => "Menu '$menuName' not found. Use mcp_tools_get_menus to see available menus.",
      ];
    }

    // SECURITY: Validate and normalize URI.
    $uriValidation = $this->validateMenuUri($uri);
    if (!$uriValidation['valid']) {
      return [
        'success' => FALSE,
        'error' => 'Invalid URI: ' . $uriValidation['reason'],
      ];
    }
    $uri = $uriValidation['uri'];
    if (($denied = $this->linkTargetDenied($uri)) !== NULL) {
      return $denied;
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::createDenied('menu_link_content', 'menu_link_content')) !== NULL) {
      return $denied;
    }

    try {
      $linkData = [
        'title' => $title,
        'link' => ['uri' => $uri],
        'menu_name' => $menuName,
        'weight' => $options['weight'] ?? 0,
        'expanded' => $options['expanded'] ?? FALSE,
        'description' => $options['description'] ?? '',
      ];

      // Handle parent link. Drupal puts a link whose parent it does not know
      // at the top, and one whose parent is in another menu into that menu;
      // the answer named the menu that was asked.
      if (isset($options['parent']) && (string) $options['parent'] !== '') {
        $parent = $this->parent((string) $options['parent'], $menuName);
        if (is_array($parent)) {
          return $parent;
        }
        $linkData['parent'] = $parent;
      }

      $menuLink = MenuLinkContent::create($linkData);
      $menuLink->save();

      $this->auditLogger->logSuccess('add_menu_link', 'menu_link_content', (string) $menuLink->id(), [
        'title' => $title,
        'menu' => $menuName,
        'uri' => $uri,
      ]);

      $data = [
        'id' => $menuLink->id(),
        'uuid' => $menuLink->uuid(),
        'title' => $title,
        'menu' => $menuName,
        'plugin_id' => $menuLink->getPluginId(),
        'message' => "Menu link '$title' added to '$menuName'" . (empty($linkData['parent'])
          ? ' at the top level (no parent). To nest a link under it, pass parent=' . $menuLink->getPluginId() . '.'
          : ' under parent ' . $linkData['parent'] . '.'),
      ];
      // The link is made either way: a page can come later.
      $warning = $this->linkTarget?->warning($uri, 'mcp_menus_update_menu_link');
      if ($warning !== NULL) {
        $data['warning'] = $warning;
        $data['message'] .= ' ' . $warning;
      }
      return ['success' => TRUE, 'data' => $data];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('add_menu_link', 'menu_link_content', 'new', ['error' => $e->getMessage()]);
      return [
        'success' => FALSE,
        'error' => 'Failed to add menu link: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Update a menu link.
   *
   * @param int $linkId
   *   Menu link content entity ID.
   * @param array $updates
   *   Fields to update: title, uri, weight, expanded, description.
   *
   * @return array
   *   Result with success status.
   */
  public function updateMenuLink(int $linkId, array $updates): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $menuLink = $this->entityTypeManager->getStorage('menu_link_content')->load($linkId);

    if (!$menuLink) {
      return [
        'success' => FALSE,
        'error' => "Menu link with ID $linkId not found. Use mcp_tools_get_menu_tree to see the links of a menu.",
      ];
    }

    // A key the tool does not read was ignored, and the answer said the
    // link was updated: "parent" and "enabled" among them.
    $keys = ['title', 'uri', 'weight', 'expanded', 'enabled', 'parent', 'description'];
    $unknown = array_diff(array_keys($updates), $keys);
    if ($unknown !== []) {
      return [
        'success' => FALSE,
        'error' => 'updates takes ' . implode(', ', $keys) . ', not ' . implode(', ', $unknown) . '. Nothing was changed.',
      ];
    }

    foreach (['enabled', 'expanded'] as $key) {
      if (isset($updates[$key]) && ($updates[$key] = FieldValue::yesOrNo($updates[$key])) === NULL) {
        return [
          'success' => FALSE,
          'error' => "$key takes true or false. Nothing was changed.",
          'code' => 'VALIDATION_ERROR',
        ];
      }
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($menuLink, 'update')) !== NULL) {
      return $denied;
    }

    try {
      if (isset($updates['title'])) {
        $menuLink->set('title', $updates['title']);
      }
      if (isset($updates['enabled'])) {
        $menuLink->set('enabled', $updates['enabled']);
      }
      if (array_key_exists('parent', $updates)) {
        // Empty is the top of the menu.
        $parent = (string) $updates['parent'] === '' ? '' : $this->parent((string) $updates['parent'], $menuLink->getMenuName());
        if (is_array($parent)) {
          return $parent;
        }
        if ($parent === $menuLink->getPluginId()) {
          return ['success' => FALSE, 'error' => 'A link cannot be its own parent. Nothing was changed.'];
        }
        // Nor a link that is under it: core keeps such a ring, and the
        // whole branch drops out of the menu and its form. Drupal's own
        // form does not offer those as a parent.
        if ($parent !== '' && in_array($menuLink->getPluginId(), $this->menuLinkManager->getParentIds($parent) ?: [], TRUE)) {
          return [
            'success' => FALSE,
            'error' => "'$parent' is under this link, so it cannot be its parent. Move that one out first. Nothing was changed.",
          ];
        }
        $menuLink->set('parent', $parent);
      }
      if (isset($updates['uri'])) {
        // SECURITY: Validate URI before updating.
        $uriValidation = $this->validateMenuUri($updates['uri']);
        if (!$uriValidation['valid']) {
          return [
            'success' => FALSE,
            'error' => 'Invalid URI: ' . $uriValidation['reason'],
          ];
        }
        if (($denied = $this->linkTargetDenied($uriValidation['uri'])) !== NULL) {
          return $denied;
        }
        $menuLink->set('link', ['uri' => $uriValidation['uri']]);
      }
      if (isset($updates['weight'])) {
        $menuLink->set('weight', $updates['weight']);
      }
      if (isset($updates['expanded'])) {
        $menuLink->set('expanded', $updates['expanded']);
      }
      if (isset($updates['description'])) {
        $menuLink->set('description', $updates['description']);
      }

      $menuLink->save();

      $this->auditLogger->logSuccess('update_menu_link', 'menu_link_content', (string) $linkId, [
        'updates' => array_keys($updates),
      ]);

      $data = [
        'id' => $linkId,
        'title' => $menuLink->getTitle(),
        'message' => "Menu link updated successfully.",
      ];
      // Only a target that was given now is looked at.
      $warning = isset($updates['uri']) ? $this->linkTarget?->warning((string) $menuLink->get('link')->uri, 'mcp_menus_update_menu_link') : NULL;
      if ($warning !== NULL) {
        $data['warning'] = $warning;
        $data['message'] .= ' ' . $warning;
      }
      return ['success' => TRUE, 'data' => $data];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('update_menu_link', 'menu_link_content', (string) $linkId, ['error' => $e->getMessage()]);
      return [
        'success' => FALSE,
        'error' => 'Failed to update menu link: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Delete a menu link.
   *
   * @param int $linkId
   *   Menu link content entity ID.
   *
   * @return array
   *   Result with success status.
   */
  public function deleteMenuLink(int $linkId): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $menuLink = $this->entityTypeManager->getStorage('menu_link_content')->load($linkId);

    if (!$menuLink) {
      return [
        'success' => FALSE,
        'error' => "Menu link with ID $linkId not found. Use mcp_tools_get_menu_tree to see the links of a menu.",
      ];
    }

    // Drupal's access, as on the site itself (EntityAccess).
    if (($denied = EntityAccess::denied($menuLink, 'delete')) !== NULL) {
      return $denied;
    }

    try {
      $title = $menuLink->getTitle();
      $menuName = $menuLink->getMenuName();
      $menuLink->delete();

      $this->auditLogger->logSuccess('delete_menu_link', 'menu_link_content', (string) $linkId, [
        'title' => $title,
        'menu' => $menuName,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $linkId,
          'message' => "Menu link '$title' deleted successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_menu_link', 'menu_link_content', (string) $linkId, ['error' => $e->getMessage()]);
      return [
        'success' => FALSE,
        'error' => 'Failed to delete menu link: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * The refusal when the user may not link to this page, or NULL.
   *
   * What core's link field asks on the menu link form (LinkAccess): the
   * permission "link to any page", or access to the page linked to. The
   * tools set any target a valid URI named.
   */
  private function linkTargetDenied(string $uri): ?array {
    $denied = EntityAccess::permissionDenied('link to any page', "link to $uri");
    if ($denied === NULL) {
      return NULL;
    }
    try {
      if (Url::fromUri($uri)->access()) {
        return NULL;
      }
    }
    catch (\Throwable) {
      // A URI core cannot make a URL of is refused by validateMenuUri().
      return NULL;
    }
    $denied['error'] = str_replace('that needs the permission "link to any page"', 'that needs the permission "link to any page", or access to that page', $denied['error']);
    return $denied;
  }

  /**
   * Validate and normalize a menu URI.
   *
   * SECURITY: This method prevents XSS attacks via javascript: URIs,
   * data exfiltration via data: URIs, and other protocol-based attacks.
   *
   * @param string $uri
   *   The URI to validate.
   *
   * @return array
   *   ['valid' => bool, 'uri' => string|null, 'reason' => string|null]
   */
  protected function validateMenuUri(string $uri): array {
    $uri = trim($uri);

    if (empty($uri)) {
      return ['valid' => FALSE, 'uri' => NULL, 'reason' => 'URI cannot be empty'];
    }

    // SECURITY: Decode URL-encoded characters to prevent bypass attempts.
    // Check both original and decoded versions against blocked patterns.
    $decodedUri = rawurldecode($uri);
    $normalizedUri = preg_replace('/\s+/', '', strtolower($decodedUri));

    // Check against blocked patterns on both original and decoded.
    foreach (self::BLOCKED_URI_PATTERNS as $pattern) {
      if (preg_match($pattern, $uri)
      || preg_match($pattern, $decodedUri)
      || preg_match($pattern, $normalizedUri)) {
        return ['valid' => FALSE, 'uri' => NULL, 'reason' => 'URI scheme is not allowed for security reasons'];
      }
    }

    // Check if URI already has a valid scheme.
    $hasScheme = FALSE;
    foreach (self::ALLOWED_URI_SCHEMES as $scheme) {
      if (str_starts_with(strtolower($uri), $scheme . ':')) {
        $hasScheme = TRUE;
        break;
      }
    }

    // If no recognized scheme, treat as internal path.
    if (!$hasScheme) {
      // Must start with / for internal paths.
      if (!str_starts_with($uri, '/')) {
        $uri = '/' . $uri;
      }
      $uri = 'internal:' . $uri;
    }

    return ['valid' => TRUE, 'uri' => $uri, 'reason' => NULL];
  }

  /**
   * The plugin id of a parent given by plugin id or id, or why it is none.
   *
   * Drupal puts a link whose parent it does not know at the top, and one
   * whose parent is in another menu into that menu; the answer named the
   * menu that was asked.
   *
   * @return string|array
   *   The plugin id, or a failed result.
   */
  protected function parent(string $given, string $menuName): string|array {
    if ($given === '0') {
      return [
        'success' => FALSE,
        'error' => "0 is no menu link. Leave parent out for a link at the top of '$menuName', or give the plugin_id of the link to put it under (mcp_tools_get_menu_tree shows them), or its id.",
      ];
    }
    $parent = $given;
    if (ctype_digit($parent) && ($parentLink = $this->entityTypeManager->getStorage('menu_link_content')->load((int) $parent))) {
      $parent = $parentLink->getPluginId();
    }
    if (!$this->menuLinkManager->hasDefinition($parent)) {
      return [
        'success' => FALSE,
        'error' => "There is no menu link '$parent' to be the parent. Give the plugin_id of a link of '$menuName' (mcp_tools_get_menu_tree shows them), or its id.",
      ];
    }
    $parentMenu = $this->menuLinkManager->getDefinition($parent)['menu_name'] ?? NULL;
    if ($parentMenu !== $menuName) {
      return [
        'success' => FALSE,
        'error' => "The parent '$parent' is in menu '$parentMenu', not '$menuName'.",
      ];
    }
    return $parent;
  }

}
