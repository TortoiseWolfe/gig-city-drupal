<?php

declare(strict_types=1);

namespace Drupal\cd_smart_date_import;

/**
 * Parses a raw RFC 5545 RRULE string into smart_date_recur entity parts.
 *
 * feeds_ical exposes a VEVENT's recurrence as the raw RRULE string
 * (e.g. "FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=20261231T235959Z"). Smart Date's
 * SmartDateRule entity (smart_date_recur) does NOT store the RRULE text in
 * its field-storage `rrule` column — that column is an integer reference to a
 * SmartDateRule entity. The entity itself is created from decomposed parts
 * (freq + limit + parameters) and reassembles the canonical RRULE string
 * internally via SmartDateRule::makeRuleFromParts().
 *
 * This class does that decomposition. It is intentionally pure (no Drupal
 * services, no I/O) so it is fully unit-testable — see RruleParserTest. The
 * Drupal-aware work (creating the entity, generating instances, expanding
 * field deltas) lives in the Feeds target plugin that consumes this output.
 *
 * IMPORTANT — UNTIL stays an RFC 5545 string, NOT a Unix timestamp. The
 * SmartDateRule entity reassembles "RRULE:FREQ=…;UNTIL=<value>" verbatim
 * (SmartDateRule::makeRuleFromParts) and hands it to the recurr library, which
 * does `new \DateTime($value)`. \DateTime parses "20261231T235959Z" /
 * "20261231" but NOT a bare unix-timestamp integer — so we must keep the
 * original calendar form. The entity even appends "T235959" itself for a
 * date-only UNTIL, so we pass the value through unchanged.
 */
final class RruleParser {

  /**
   * RRULE FREQ values smart_date_recur supports.
   */
  private const VALID_FREQ = ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'];

  /**
   * Decomposes an RRULE string into SmartDateRule::create() parts.
   *
   * @param string $rrule
   *   The raw RRULE string, with or without a leading "RRULE:" prefix.
   * @param int $start
   *   The event start as a Unix timestamp (from the feed's dtstart).
   * @param int $end
   *   The event end as a Unix timestamp (from the feed's dtend).
   *
   * @return array{freq: string, limit: string, parameters: string, start: int, end: int}|null
   *   The decomposed parts, or NULL when the string is not a valid recurrence
   *   (empty, no FREQ, or an unrecognised FREQ) — signalling the caller to
   *   treat the event as a single, non-recurring occurrence.
   */
  public static function parse(string $rrule, int $start, int $end): ?array {
    $rrule = trim($rrule);
    if ($rrule === '') {
      return NULL;
    }

    // Strip a leading "RRULE:" property name if present.
    if (stripos($rrule, 'RRULE:') === 0) {
      $rrule = substr($rrule, strlen('RRULE:'));
    }

    // Split into KEY=VALUE pairs, normalising keys to uppercase. Preserve the
    // written order so reassembled parameters are stable for tests + diffs.
    $pairs = [];
    foreach (explode(';', $rrule) as $segment) {
      $segment = trim($segment);
      if ($segment === '' || !str_contains($segment, '=')) {
        // Ignore empty or malformed segments rather than failing the import.
        continue;
      }
      [$key, $value] = explode('=', $segment, 2);
      $key = strtoupper(trim($key));
      $value = trim($value);
      if ($key !== '') {
        $pairs[$key] = $value;
      }
    }

    $freq = isset($pairs['FREQ']) ? strtoupper($pairs['FREQ']) : '';
    if (!in_array($freq, self::VALID_FREQ, TRUE)) {
      return NULL;
    }

    // COUNT or UNTIL becomes the rule's limit. RFC 5545 forbids both; if both
    // are somehow present, COUNT wins (it is unambiguous, no tz conversion).
    $limit = '';
    if (isset($pairs['COUNT'])) {
      $limit = 'COUNT=' . (int) $pairs['COUNT'];
    }
    elseif (isset($pairs['UNTIL'])) {
      // Keep the original RFC 5545 calendar form (e.g. 20261231T235959Z or
      // 20261231) — the SmartDateRule entity + recurr parse it as a date,
      // not a timestamp. Uppercase only the trailing 'z' for consistency.
      $until = strtoupper(trim($pairs['UNTIL']));
      $limit = 'UNTIL=' . $until;
    }

    // Everything that is not FREQ/COUNT/UNTIL is a rule parameter, rejoined
    // in original order (INTERVAL, BYDAY, BYMONTHDAY, BYMONTH, BYSETPOS, …).
    $params = [];
    foreach ($pairs as $key => $value) {
      if ($key === 'FREQ' || $key === 'COUNT' || $key === 'UNTIL') {
        continue;
      }
      $params[] = $key . '=' . strtoupper($value);
    }

    return [
      'freq' => $freq,
      'limit' => $limit,
      'parameters' => implode(';', $params),
      'start' => $start,
      'end' => $end,
    ];
  }

}
