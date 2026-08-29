<?php

declare(strict_types=1);

namespace Drupal\Tests\byte_menu\Unit;

use Drupal\byte_menu\Twig\MenuExtension;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the MenuExtension Twig extension.
 *
 * @group byte_menu
 * @coversDefaultClass \Drupal\byte_menu\Twig\MenuExtension
 */
class MenuExtensionTest extends TestCase {

  /**
   * Tests that the extension registers the correct Twig function.
   */
  public function testRegistersByteMenuTreeFunction(): void {
    $extension = new MenuExtension();
    $functions = $extension->getFunctions();

    $this->assertCount(1, $functions);
    $this->assertSame('byte_menu_tree', $functions[0]->getName());
  }

  /**
   * Tests that getMenuTree method exists and accepts a string parameter.
   */
  public function testGetMenuTreeMethodExists(): void {
    $extension = new MenuExtension();
    $reflection = new \ReflectionMethod($extension, 'getMenuTree');

    $this->assertTrue($reflection->isPublic());
    $this->assertCount(1, $reflection->getParameters());
    $this->assertSame('menu_name', $reflection->getParameters()[0]->getName());
    $this->assertSame('string', $reflection->getParameters()[0]->getType()->getName());
    $this->assertSame('array', $reflection->getReturnType()->getName());
  }

}
