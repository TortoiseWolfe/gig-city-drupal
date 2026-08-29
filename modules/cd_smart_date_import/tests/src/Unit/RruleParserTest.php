<?php

declare(strict_types=1);

namespace Drupal\Tests\cd_smart_date_import\Unit;

use Drupal\cd_smart_date_import\RruleParser;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the pure RRULE-string parser.
 *
 * The parser turns a raw RFC 5545 RRULE string (as feeds_ical exposes it,
 * e.g. "FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=20261231T235959Z") into the three
 * string parts that smart_date_recur's SmartDateRule entity consumes:
 * freq, limit ("COUNT=n" | "UNTIL=<unix-ts>" | ""), and parameters
 * (everything else, semicolon-joined). start/end are the feed's
 * dtstart/dtend timestamps, passed through verbatim.
 *
 * @group cd_smart_date_import
 * @coversDefaultClass \Drupal\cd_smart_date_import\RruleParser
 */
final class RruleParserTest extends TestCase {

  /**
   * A WEEKLY rule with BYDAY + UNTIL splits into freq / limit / parameters.
   *
   * @covers ::parse
   */
  public function testWeeklyWithBydayAndUntil(): void {
    $start = 1735732800;
    $end = 1735736400;
    $result = RruleParser::parse('FREQ=WEEKLY;BYDAY=MO,WE;UNTIL=20261231T235959Z', $start, $end);

    $this->assertIsArray($result);
    $this->assertSame('WEEKLY', $result['freq']);
    $this->assertSame('BYDAY=MO,WE', $result['parameters']);
    // UNTIL is kept as its original RFC 5545 calendar form — the
    // SmartDateRule entity + recurr parse it as a date, not a timestamp.
    $this->assertSame('UNTIL=20261231T235959Z', $result['limit']);
    $this->assertSame($start, $result['start']);
    $this->assertSame($end, $result['end']);
  }

  /**
   * COUNT becomes the limit; INTERVAL stays in parameters.
   *
   * @covers ::parse
   */
  public function testDailyWithCountAndInterval(): void {
    $result = RruleParser::parse('FREQ=DAILY;COUNT=10;INTERVAL=2', 100, 200);

    $this->assertSame('DAILY', $result['freq']);
    $this->assertSame('COUNT=10', $result['limit']);
    $this->assertSame('INTERVAL=2', $result['parameters']);
  }

  /**
   * No COUNT/UNTIL means an unlimited rule (empty limit).
   *
   * @covers ::parse
   */
  public function testMonthlyUnlimited(): void {
    $result = RruleParser::parse('FREQ=MONTHLY;BYMONTHDAY=15', 100, 200);

    $this->assertSame('MONTHLY', $result['freq']);
    $this->assertSame('', $result['limit']);
    $this->assertSame('BYMONTHDAY=15', $result['parameters']);
  }

  /**
   * A bare FREQ with no extra rule parts yields empty parameters + limit.
   *
   * @covers ::parse
   */
  public function testBareFreq(): void {
    $result = RruleParser::parse('FREQ=YEARLY', 100, 200);

    $this->assertSame('YEARLY', $result['freq']);
    $this->assertSame('', $result['limit']);
    $this->assertSame('', $result['parameters']);
  }

  /**
   * A leading "RRULE:" prefix is stripped before parsing.
   *
   * @covers ::parse
   */
  public function testRrulePrefixStripped(): void {
    $result = RruleParser::parse('RRULE:FREQ=WEEKLY;INTERVAL=1', 100, 200);

    $this->assertSame('WEEKLY', $result['freq']);
    $this->assertSame('INTERVAL=1', $result['parameters']);
  }

  /**
   * Lowercase keys/values are normalised to canonical RRULE casing.
   *
   * @covers ::parse
   */
  public function testLowercaseKeysNormalised(): void {
    $result = RruleParser::parse('freq=weekly;byday=mo', 100, 200);

    $this->assertSame('WEEKLY', $result['freq']);
    $this->assertSame('BYDAY=MO', $result['parameters']);
  }

  /**
   * Parameter token order is preserved as written.
   *
   * @covers ::parse
   */
  public function testParameterOrderPreserved(): void {
    $result = RruleParser::parse('FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;WKST=MO', 100, 200);

    $this->assertSame('INTERVAL=2;BYDAY=MO,WE;WKST=MO', $result['parameters']);
  }

  /**
   * A floating (no-Z) UNTIL passes through as its RFC calendar string.
   *
   * @covers ::parse
   */
  public function testUntilFloatingPassthrough(): void {
    $result = RruleParser::parse('FREQ=WEEKLY;UNTIL=20261231T235959', 100, 200);

    $this->assertSame('UNTIL=20261231T235959', $result['limit']);
  }

  /**
   * A date-only UNTIL passes through verbatim; the entity appends T235959.
   *
   * @covers ::parse
   */
  public function testUntilDateOnlyPassthrough(): void {
    $result = RruleParser::parse('FREQ=WEEKLY;UNTIL=20261231', 100, 200);

    $this->assertSame('UNTIL=20261231', $result['limit']);
  }

  /**
   * An empty / whitespace string is not a recurrence → NULL (one-off path).
   *
   * @covers ::parse
   */
  public function testEmptyStringReturnsNull(): void {
    $this->assertNull(RruleParser::parse('', 100, 200));
    $this->assertNull(RruleParser::parse('   ', 100, 200));
  }

  /**
   * A string with no FREQ is not a valid recurrence → NULL.
   *
   * @covers ::parse
   */
  public function testNoFreqReturnsNull(): void {
    $this->assertNull(RruleParser::parse('INTERVAL=2;BYDAY=MO', 100, 200));
  }

  /**
   * An unrecognised FREQ value is rejected → NULL.
   *
   * @covers ::parse
   */
  public function testInvalidFreqReturnsNull(): void {
    $this->assertNull(RruleParser::parse('FREQ=FORTNIGHTLY;BYDAY=MO', 100, 200));
  }

  /**
   * Garbage segments without an '=' are ignored, not fatal.
   *
   * @covers ::parse
   */
  public function testGarbageSegmentsIgnored(): void {
    $result = RruleParser::parse('FREQ=WEEKLY;;garbage;BYDAY=MO', 100, 200);

    $this->assertSame('WEEKLY', $result['freq']);
    $this->assertSame('BYDAY=MO', $result['parameters']);
  }

}
