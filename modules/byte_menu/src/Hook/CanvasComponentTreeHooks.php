<?php

declare(strict_types=1);

namespace Drupal\byte_menu\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Normalizes Canvas component-tree blank values that block publishing.
 *
 * Issue #91 (CD; ported from Eduity #64): a content editor cannot publish a
 * Canvas page they have edited — the "Review changes" panel reports "This value
 * should not be blank" and Publish is rejected.
 *
 * Root cause, traced live against Canvas on Eduity (2026-06-03):
 * - A canvas_page component-tree item can carry an empty-string `label`,
 *   `slot`, or `parent_uuid` where the data model expects NULL. Canvas's
 *   ComponentTreeStructureConstraintValidator applies NotBlank(allowNull: TRUE)
 *   to exactly those three keys, so NULL passes but "" is rejected as blank.
 * - The Canvas editor's layout API serves a stored `label:""` back to the
 *   client as `name:""`. On save, ClientServerConversionTrait writes
 *   `label = name` for any `name !== NULL` (no empty-string coercion), so the
 *   "" round-trips verbatim — every edit re-perpetuates the blank rather than
 *   healing it.
 *
 * The fix must run BEFORE entity validation. In the publish flow the entity is
 * rebuilt from the autosave store via EntityStorage::create(), which fires
 * hook_ENTITY_TYPE_field_values_init() at the end of initFieldValues()
 * (ContentEntityStorageBase::290) — and only THEN does ApiAutoSaveController::
 * post() call $entity->validate() before $entity->save(). A presave hook fires
 * inside save(), AFTER validation has already rejected the publish, so it would
 * be too late as the load-bearing fix. field_values_init is the correct
 * interception point; presave is added too as defense-in-depth so an empty
 * string is never persisted by any save path (e.g. the low-level content PATCH
 * that uses load()+set() instead of create()).
 *
 * This is a local shim for an upstream Canvas defect: the cleanest fix is for
 * ClientServerConversionTrait to coerce ""->NULL at the conversion chokepoint.
 * Remove this class once Canvas ships the coercion.
 *
 * NOTE: this is the SAVE-PATH normalizer only — it does NOT re-save existing
 * canvas_page entities. A reconciler that re-saves pages would wedge pending
 * autosave drafts (EntityChanged 422, proven on Eduity 2026-06-09). Historical
 * empty strings self-heal on the next edit+publish, when field_values_init
 * fires and "" becomes NULL.
 *
 * @see \Drupal\canvas\Controller\ApiAutoSaveController::post()
 * @see \Drupal\canvas\AutoSave\AutoSaveManager
 * @see \Drupal\canvas\Controller\ClientServerConversionTrait
 * @see \Drupal\canvas\Plugin\Validation\Constraint\ComponentTreeStructureConstraintValidator
 * @see \Drupal\Core\Entity\ContentEntityStorageBase::initFieldValues()
 */
final class CanvasComponentTreeHooks {

  /**
   * The Canvas component-tree field on canvas_page entities.
   */
  private const string COMPONENTS_FIELD = 'components';

  /**
   * Item keys whose empty-string values must be normalized to NULL.
   *
   * These are exactly the keys Canvas validates with NotBlank(allowNull: TRUE):
   * NULL is accepted as "absent", "" is rejected as blank.
   */
  private const array NULLABLE_KEYS = ['slot', 'label', 'parent_uuid'];

  /**
   * Implements hook_ENTITY_TYPE_field_values_init() for canvas_page.
   *
   * The load-bearing fix: runs during storage create() — which the Canvas
   * publish flow uses to rebuild the entity from autosave data immediately
   * before validating it — so blank slot/label/parent_uuid are NULL by the
   * time the NotBlank constraint runs and Publish succeeds.
   */
  #[Hook('canvas_page_field_values_init')]
  public function canvasPageFieldValuesInit(EntityInterface $entity): void {
    $this->normalizeBlankComponentValues($entity);
  }

  /**
   * Implements hook_ENTITY_TYPE_presave() for canvas_page.
   *
   * Defense-in-depth: ensures an empty string is never persisted by any save
   * path, including ones that load()+set() rather than create() (so they never
   * fire field_values_init). Does not by itself unblock publish — validation
   * already ran before save — but guarantees a clean round-trip thereafter.
   */
  #[Hook('canvas_page_presave')]
  public function canvasPagePresave(EntityInterface $entity): void {
    $this->normalizeBlankComponentValues($entity);
  }

  /**
   * Converts empty-string slot/label/parent_uuid on the component tree to NULL.
   *
   * No-ops unless the entity is fieldable, has a populated `components` field,
   * and that field actually contains empty-string values to normalize.
   */
  private function normalizeBlankComponentValues(EntityInterface $entity): void {
    if (!$entity instanceof FieldableEntityInterface) {
      return;
    }
    if (!$entity->hasField(self::COMPONENTS_FIELD)) {
      return;
    }

    $field = $entity->get(self::COMPONENTS_FIELD);
    if ($field->isEmpty()) {
      return;
    }

    // getValue() returns a raw array of component items, each an associative
    // array with keys like uuid, component_id, parent_uuid, slot, label, inputs.
    $items = $field->getValue();
    $normalized = self::normalizeItems($items);
    if ($normalized !== $items) {
      $entity->set(self::COMPONENTS_FIELD, $normalized);
    }
  }

  /**
   * Pure transform: empty-string slot/label/parent_uuid on each item -> NULL.
   *
   * Extracted as a public static so the transform is unit-testable without a
   * Drupal kernel. Only touches keys that exist and are exactly '' — never adds
   * a key, never alters NULL, non-empty, or any other item field.
   *
   * @param array $items
   *   Raw component-tree item values (from ComponentTreeItemList::getValue()).
   *
   * @return array
   *   The items with empty-string slot/label/parent_uuid converted to NULL.
   */
  public static function normalizeItems(array $items): array {
    foreach ($items as $delta => $item) {
      if (!is_array($item)) {
        continue;
      }
      foreach (self::NULLABLE_KEYS as $key) {
        if (array_key_exists($key, $item) && $item[$key] === '') {
          $items[$delta][$key] = NULL;
        }
      }
    }
    return $items;
  }

}
