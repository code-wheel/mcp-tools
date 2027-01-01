<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\Core\Menu\MenuTreeParameters;

/**
 * Service for menu operations.
 */
class MenuService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected MenuLinkTreeInterface $menuLinkTree,
    protected ?AccountInterface $currentUser = NULL,
  ) {}

  /**
   * Get all menus.
   *
   * @return array
   *   All menus with link counts.
   */
  public function getMenus(): array {
    $menuStorage = $this->entityTypeManager->getStorage('menu');
    $menus = $menuStorage->loadMultiple();

    $result = [];
    foreach ($menus as $menu) {
      $tree = $this->menuLinkTree->load($menu->id(), new MenuTreeParameters());
      // As getMenuTree(): the links the user may reach, all of them for who
      // manages menus. The count told of the others.
      if (EntityAccess::applies() && !$this->currentUser?->hasPermission('administer menu')) {
        $tree = $this->menuLinkTree->transform($tree, [['callable' => 'menu.default_tree_manipulators:checkAccess']]);
      }

      $result[] = [
        'id' => $menu->id(),
        'label' => $menu->label(),
        'description' => $menu->getDescription(),
        'link_count' => $this->countLinks($tree),
      ];
    }

    return [
      'total_menus' => count($result),
      'menus' => $result,
    ];
  }

  /**
   * Get menu tree structure.
   *
   * @param string $menuName
   *   Menu machine name.
   * @param int $maxDepth
   *   Maximum depth to return.
   *
   * @return array
   *   Menu tree structure.
   */
  public function getMenuTree(string $menuName, int $maxDepth = 5): array {
    $menu = $this->entityTypeManager->getStorage('menu')->load($menuName);
    if (!$menu) {
      return [
        'error' => "Menu '$menuName' not found. Use mcp_tools_get_menus to see available menus.",
      ];
    }

    $parameters = new MenuTreeParameters();
    $parameters->setMaxDepth($maxDepth);

    $tree = $this->menuLinkTree->load($menuName, $parameters);

    // Apply manipulators. A menu manager sees every link with its own
    // title, as on the menu's form (Menu UI checks no link's access there);
    // anyone else only what they may reach (buildTreeArray()).
    $manager = EntityAccess::applies() && $this->currentUser?->hasPermission('administer menu');
    $manipulators = [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ];
    if ($manager) {
      array_shift($manipulators);
    }
    $tree = $this->menuLinkTree->transform($tree, $manipulators);

    return [
      'menu' => $menuName,
      'label' => $menu->label(),
      'tree' => $this->buildTreeArray($tree, $manager || !EntityAccess::applies()),
    ];
  }

  /**
   * Build array representation of menu tree.
   *
   * @param array $tree
   *   Menu tree.
   * @param bool $disabledToo
   *   Whether disabled links are in it, for who manages menus. Core takes
   *   them out only when it builds the menu for a page.
   *
   * @return array
   *   Array representation.
   */
  protected function buildTreeArray(array $tree, bool $disabledToo = TRUE): array {
    $result = [];

    foreach ($tree as $element) {
      // A link the user may not reach is left out, with what is under it:
      // core's check put a placeholder in its place, which kept the link's
      // plugin ID and entity ID (audit of 1.0.0-beta43).
      $access = $element->access ?? NULL;
      if ($access !== NULL && !$access->isAllowed()) {
        continue;
      }
      $link = $element->link;
      if (!$disabledToo && !$link->isEnabled()) {
        continue;
      }
      $item = [
        // What a link's parent is given as: a tree with no ids left a model
        // to guess the parent it was told to give.
        'plugin_id' => $link->getPluginId(),
        'id' => isset($link->getMetaData()['entity_id']) ? (int) $link->getMetaData()['entity_id'] : NULL,
        'title' => $link->getTitle(),
        'url' => $link->getUrlObject()->toString(),
        'enabled' => $link->isEnabled(),
        'expanded' => $link->isExpanded(),
        'weight' => $link->getWeight(),
        'children' => [],
      ];

      if ($element->hasChildren) {
        $item['children'] = $this->buildTreeArray($element->subtree, $disabledToo);
      }

      $result[] = $item;
    }

    return $result;
  }

  /**
   * Count links in tree.
   *
   * @param array $tree
   *   Menu tree.
   *
   * @return int
   *   Link count.
   */
  protected function countLinks(array $tree): int {
    $count = 0;
    foreach ($tree as $element) {
      // One the user may not reach (not set: nobody asked, all are counted).
      if (isset($element->access) && !$element->access->isAllowed()) {
        continue;
      }
      $count++;
      if ($element->hasChildren) {
        $count += $this->countLinks($element->subtree);
      }
    }
    return $count;
  }

}
