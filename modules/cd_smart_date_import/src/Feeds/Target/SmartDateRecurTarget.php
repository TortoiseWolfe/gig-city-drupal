<?php

declare(strict_types=1);

namespace Drupal\cd_smart_date_import\Feeds\Target;

use Drupal\cd_smart_date_import\RruleParser;
use Drupal\smart_date\Feeds\Target\SmartDate as SmartDateTargetBase;
use Drupal\smart_date_recur\Entity\SmartDateRule;

/**
 * A smartdate Feeds target that materialises RRULE recurrence on import.
 *
 * The stock smart_date Feeds target (smart_date_feeds_target) maps an iCal
 * VEVENT's RRULE straight into the field's `rrule` column. But that column is
 * an INTEGER reference to a smart_date_rule entity, not the RRULE text — so
 * every recurring event fails validation with
 * "field_when.0.rrule: This value should be of the correct primitive type"
 * (issue #95). 361 recurring VEVENTs in the Cherry St Tavern feed silently
 * failed to import.
 *
 * This target extends the stock one and overrides prepareValues() — the loop
 * that turns the incoming source rows into field deltas — so a single
 * recurring source row is expanded into one delta per occurrence:
 *   1. Parse the raw RRULE string into freq/limit/parameters (RruleParser).
 *   2. Create a smart_date_rule entity from those parts + dtstart/dtend.
 *   3. Generate occurrence instances within a bounded horizon.
 *   4. Emit one field delta per instance, each referencing the rule's integer
 *      id — exactly the shape Smart Date's own widget produces and the
 *      fullcalendar view renders (one calendar marker per delta).
 * Non-recurring rows pass through the parent unchanged.
 *
 * This MUST happen in the target (during Feeds' map step) because the entity
 * is validated BEFORE it is saved — a hook_node_presave fix would run too
 * late, after validation has already rejected the string. The companion
 * hook_feeds_targets_alter() in cd_smart_date_import.module pins field_when to
 * this plugin so it deterministically wins over the stock target.
 *
 * @FeedsTarget(
 *   id = "cd_smart_date_recur_target",
 *   field_types = {"smartdate"}
 * )
 */
class SmartDateRecurTarget extends SmartDateTargetBase {

  /**
   * How far ahead (months) to materialise instances of a recurring rule.
   *
   * Bounded (together with BACKFILL_DAYS) so a series — limited OR unlimited —
   * never generates more occurrences than the calendar needs. fullcalendar_view
   * serialises every delta into the page's drupalSettings JSON at ~1.5-2 MB
   * each, so an unbounded series exhausted PHP's 512 MB limit on /calendar
   * (#95 verification). The import re-runs every 12 h, so the window rolls
   * forward continuously.
   *
   * Public because post_install.php reuses it to cap snapshot-restored rules
   * that predate the UNTIL-baking fix (#200).
   */
  public const HORIZON_MONTHS = 3;

  /**
   * How far back (days) to keep occurrences, so the current period still shows.
   *
   * A small backward buffer means a weekly series' occurrence earlier this week
   * remains on the calendar; everything older is dropped to keep the page light.
   *
   * Public for symmetry with HORIZON_MONTHS (post_install.php reuse).
   */
  public const BACKFILL_DAYS = 7;

  /**
   * {@inheritdoc}
   */
  protected function prepareValues(array $values) {
    // Let the parent coerce each row (end_value fallback, duration, and the
    // EmptyFeedException handling) first, then expand recurring rows.
    $prepared = parent::prepareValues($values);

    $expanded = [];
    foreach ($prepared as $row) {
      $instances = $this->expandRecurringRow($row);
      if ($instances === NULL) {
        // Not a recurring row (or expansion not possible) — keep as-is, but
        // make sure no raw RRULE string is left in the integer rrule column.
        unset($row['rrule']);
        $expanded[] = $row;
        continue;
      }
      foreach ($instances as $instance) {
        $expanded[] = $instance;
      }
    }

    return $expanded;
  }

  /**
   * Expands one source row into per-instance deltas if it carries an RRULE.
   *
   * @param array $row
   *   A single prepared source row (value, end_value, duration, rrule, …).
   *
   * @return array[]|null
   *   An array of field deltas (one per occurrence), or NULL when the row is
   *   not a parseable recurrence and should be kept as a single occurrence.
   */
  protected function expandRecurringRow(array $row): ?array {
    if (empty($row['rrule']) || !is_string($row['rrule']) || empty($row['value'])) {
      return NULL;
    }

    $start = (int) $row['value'];
    $end = isset($row['end_value']) ? (int) $row['end_value'] : $start;

    $parts = RruleParser::parse($row['rrule'], $start, $end);
    if ($parts === NULL) {
      // Has an "rrule" value but it isn't a recurrence we can parse — treat as
      // a one-off so the event still imports (the caller strips the string).
      return NULL;
    }

    $timezone = $row['timezone'] ?? NULL;
    $rule = $this->buildRule($parts, $timezone);
    $instances = $this->generateInstances($rule);
    if (empty($instances)) {
      // Recurrence produced no occurrences in range (e.g. fully past). Drop the
      // just-created rule so it doesn't orphan, and fall back to a one-off.
      $rule->delete();
      return NULL;
    }

    $rid = (int) $rule->id();
    $deltas = [];
    foreach ($instances as $index => $instance) {
      $i_start = (int) $instance['value'];
      $i_end = (int) $instance['end_value'];
      $delta = [
        'value' => $i_start,
        'end_value' => $i_end,
        'duration' => (int) round(($i_end - $i_start) / 60),
        'rrule' => $rid,
        'rrule_index' => $index,
      ];
      if ($timezone !== NULL) {
        $delta['timezone'] = $timezone;
      }
      $deltas[] = $delta;
    }

    return $deltas;
  }

  /**
   * Creates and saves a smart_date_rule entity from parsed RRULE parts.
   *
   * @param array $parts
   *   The output of RruleParser::parse() (freq, limit, parameters, start, end).
   * @param string|null $timezone
   *   The feed timezone, applied to the rule when provided.
   *
   * @return \Drupal\smart_date_recur\Entity\SmartDateRule
   *   The saved rule entity (with an id and generated instances stored).
   */
  protected function buildRule(array $parts, ?string $timezone): SmartDateRule {
    $after = strtotime('-' . static::BACKFILL_DAYS . ' days');
    $before = strtotime('+' . static::HORIZON_MONTHS . ' months');

    // A feed RRULE with no COUNT/UNTIL must NOT be stored as an open-ended
    // rule: smart_date_recur's cron selects every rule whose `limit` column is
    // NULL (RuleStorage::getRuleIdsToCheck) and re-extends it via
    // SmartDateRule::getNewInstances(), which resolves its window through
    // getMonthsLimit($this) — passing the RULE entity, not the field
    // definition. SmartDateRule has neither getThirdPartySetting() nor
    // getSetting(), so the lookup falls through to the hard-coded 12-month
    // default and our field's month_limit=3 is never consulted (verified live
    // on smart_date 4.2.8, 2026-07-02: one cron run grew each weekly series
    // 14 -> 53 deltas, which made /calendar's render exceed the 60 s FPM kill
    // — #200). Baking UNTIL at the horizon keeps cron's isNull('limit') query
    // from ever selecting imported rules; the 12 h re-import rolls the window
    // forward (skip_hash_check: true on all three feed types — REQUIRED, or
    // feeds skips unchanged VEVENTs and this UNTIL becomes a one-shot fuse
    // that silently drops the series off /calendar ~3 months out), so cron
    // extension is never wanted here.
    //
    // Date-only format on purpose: it is what smart_date_recur's own widget
    // stores, so the edit form's "Ends / On Date" input round-trips. The
    // 'Ymd\THis\Z' form renders a BLANK date input there, and a routine
    // editor re-save would then store limit='' — reverting the rule to
    // open-ended and re-arming the 12-month cron growth. makeRuleFromParts()
    // appends T235959 to date-only UNTILs itself.
    if ($parts['limit'] === '') {
      $parts['limit'] = 'UNTIL=' . gmdate('Y-m-d', $before);
    }

    $rule = SmartDateRule::create([
      'freq' => $parts['freq'],
      'limit' => $parts['limit'],
      'parameters' => $parts['parameters'],
      'start' => $parts['start'],
      'end' => $parts['end'],
      'entity_type' => 'node',
      'bundle' => 'event',
      'field_name' => 'field_when',
      'unlimited' => FALSE,
    ]);
    if ($timezone !== NULL && method_exists($rule, 'setTimezone')) {
      $rule->setTimezone($timezone);
    }

    // Materialise occurrences within a bounded FORWARD window and store them
    // on the rule. The window is applied to EVERY rule — limited (COUNT/UNTIL)
    // and unlimited alike — because even a finite series can have hundreds of
    // occurrences, and fullcalendar_view serialises every delta into the page
    // (each costs ~1.5-2 MB at render). Generating the whole history blew PHP's
    // 512 MB limit on /calendar (#95 verification). A small backward buffer
    // keeps the current period's occurrence visible; the import re-runs every
    // 12 h so the window rolls forward continuously.
    $instances = $rule->getRuleInstances($before, $after);
    $rule->set('instances', ['data' => $instances]);
    $rule->save();

    return $rule;
  }

  /**
   * Returns the rule's occurrences as an ordered list of value/end_value.
   *
   * @param \Drupal\smart_date_recur\Entity\SmartDateRule $rule
   *   A saved rule entity.
   *
   * @return array[]
   *   Each element: ['value' => int, 'end_value' => int], in chronological
   *   order. Empty if the rule produced no instances.
   */
  protected function generateInstances(SmartDateRule $rule): array {
    $stored = $rule->get('instances')->getValue();
    $instances = (is_array($stored) && isset($stored[0]['data'])) ? $stored[0]['data'] : [];
    if (!is_array($instances)) {
      return [];
    }
    // getRuleInstances() keys by occurrence index; keep order, normalise keys.
    ksort($instances);
    return array_values(array_filter($instances, static function ($i) {
      return isset($i['value'], $i['end_value']);
    }));
  }

}
