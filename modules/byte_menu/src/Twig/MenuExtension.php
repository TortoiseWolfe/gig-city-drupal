<?php

declare(strict_types=1);

namespace Drupal\byte_menu\Twig;

use Drupal\Core\Menu\MenuTreeParameters;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Provides byte_menu_tree() Twig function.
 *
 * Canvas strips menu children from the render pipeline. This function
 * loads the full menu tree directly, bypassing Canvas.
 */
class MenuExtension extends AbstractExtension {

  public function getFunctions(): array {
    return [
      new TwigFunction('byte_menu_tree', [$this, 'getMenuTree']),
    ];
  }

  public function getMenuTree(string $menu_name): array {
    $menu_tree = \Drupal::service('menu.link_tree');
    $parameters = new MenuTreeParameters();
    $parameters->setMaxDepth(2);
    $tree = $menu_tree->load($menu_name, $parameters);
    $manipulators = [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
    ];
    $tree = $menu_tree->transform($tree, $manipulators);
    $build = $menu_tree->build($tree);
    return $build['#items'] ?? [];
  }

}
