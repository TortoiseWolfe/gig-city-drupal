<?php

declare(strict_types=1);

namespace Drupal\Tests\byte_menu\Unit;

use Drupal\byte_menu\Hook\CanvasComponentTreeHooks;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the Canvas component-tree blank-value normalizer (#91).
 *
 * @group byte_menu
 * @coversDefaultClass \Drupal\byte_menu\Hook\CanvasComponentTreeHooks
 */
class CanvasComponentTreeHooksTest extends TestCase {

  /**
   * Empty-string slot/label/parent_uuid are converted to NULL.
   *
   * @covers ::normalizeItems
   */
  public function testEmptyStringsBecomeNull(): void {
    $items = [
      [
        'uuid' => '52a71563-0e39-421d-8d72-625fe2a6458f',
        'component_id' => 'sdc.byte_theme.section',
        'parent_uuid' => '',
        'slot' => '',
        'label' => '',
        'inputs' => '{"columns":"100"}',
      ],
    ];

    $result = CanvasComponentTreeHooks::normalizeItems($items);

    $this->assertNull($result[0]['parent_uuid']);
    $this->assertNull($result[0]['slot']);
    $this->assertNull($result[0]['label']);
    // Non-target fields are untouched.
    $this->assertSame('52a71563-0e39-421d-8d72-625fe2a6458f', $result[0]['uuid']);
    $this->assertSame('sdc.byte_theme.section', $result[0]['component_id']);
    $this->assertSame('{"columns":"100"}', $result[0]['inputs']);
  }

  /**
   * Values that are already NULL are left as NULL.
   *
   * @covers ::normalizeItems
   */
  public function testNullValuesUnchanged(): void {
    $items = [
      [
        'uuid' => 'caf4166b-0000-0000-0000-000000000000',
        'parent_uuid' => NULL,
        'slot' => NULL,
        'label' => NULL,
      ],
    ];

    $result = CanvasComponentTreeHooks::normalizeItems($items);

    $this->assertNull($result[0]['parent_uuid']);
    $this->assertNull($result[0]['slot']);
    $this->assertNull($result[0]['label']);
  }

  /**
   * Non-empty slot/label/parent_uuid values are preserved verbatim.
   *
   * @covers ::normalizeItems
   */
  public function testNonEmptyValuesPreserved(): void {
    $items = [
      [
        'uuid' => '5929ceae-0000-0000-0000-000000000000',
        'parent_uuid' => '52a71563-0e39-421d-8d72-625fe2a6458f',
        'slot' => 'main_slot',
        'label' => 'My Heading',
      ],
    ];

    $result = CanvasComponentTreeHooks::normalizeItems($items);

    $this->assertSame('52a71563-0e39-421d-8d72-625fe2a6458f', $result[0]['parent_uuid']);
    $this->assertSame('main_slot', $result[0]['slot']);
    $this->assertSame('My Heading', $result[0]['label']);
  }

  /**
   * Missing keys are never added by the transform.
   *
   * @covers ::normalizeItems
   */
  public function testMissingKeysNotAdded(): void {
    $items = [
      [
        'uuid' => '72dcb321-0000-0000-0000-000000000000',
        'component_id' => 'sdc.byte_theme.hero',
        // No slot, label, or parent_uuid keys at all.
      ],
    ];

    $result = CanvasComponentTreeHooks::normalizeItems($items);

    $this->assertArrayNotHasKey('slot', $result[0]);
    $this->assertArrayNotHasKey('label', $result[0]);
    $this->assertArrayNotHasKey('parent_uuid', $result[0]);
    $this->assertSame($items, $result);
  }

  /**
   * An empty item list returns an empty list.
   *
   * @covers ::normalizeItems
   */
  public function testEmptyListUnchanged(): void {
    $this->assertSame([], CanvasComponentTreeHooks::normalizeItems([]));
  }

  /**
   * Mixed items: only the empty strings on the right keys change.
   *
   * @covers ::normalizeItems
   */
  public function testMixedItemsOnlyEmptyStringsOnTargetKeysChange(): void {
    $items = [
      // Item 0: blank slot + label, valid parent_uuid.
      [
        'uuid' => 'a',
        'parent_uuid' => 'parent-uuid',
        'slot' => '',
        'label' => '',
      ],
      // Item 1: valid slot, blank label only.
      [
        'uuid' => 'b',
        'parent_uuid' => 'parent-uuid',
        'slot' => 'main_slot',
        'label' => '',
      ],
      // Item 2: a non-target field that happens to be '' is left alone.
      [
        'uuid' => 'c',
        'slot' => 'header_slot',
        'label' => 'Kept',
        'inputs' => '',
      ],
    ];

    $result = CanvasComponentTreeHooks::normalizeItems($items);

    $this->assertNull($result[0]['slot']);
    $this->assertNull($result[0]['label']);
    $this->assertSame('parent-uuid', $result[0]['parent_uuid']);

    $this->assertSame('main_slot', $result[1]['slot']);
    $this->assertNull($result[1]['label']);

    $this->assertSame('header_slot', $result[2]['slot']);
    $this->assertSame('Kept', $result[2]['label']);
    // A non-target field with '' is NOT normalized.
    $this->assertSame('', $result[2]['inputs']);
  }

  /**
   * Non-array items are skipped without error.
   *
   * @covers ::normalizeItems
   */
  public function testNonArrayItemsSkipped(): void {
    $items = ['not-an-array', ['slot' => '', 'label' => '']];

    $result = CanvasComponentTreeHooks::normalizeItems($items);

    $this->assertSame('not-an-array', $result[0]);
    $this->assertNull($result[1]['slot']);
    $this->assertNull($result[1]['label']);
  }

}
