<?php

declare(strict_types=1);

namespace Drupal\Tests\cd_feeds_ical_url\Unit;

use Drupal\cd_feeds_ical_url\Feeds\Parser\IcalUrlParser;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for IcalUrlParser::getMappingSources() (#148 / #77).
 *
 * The parser's whole reason to exist is exposing the VEVENT URL property as a
 * mappable Feeds source so an imported event's URL can land on
 * field_external_url. These tests pin that contract: the `url` source is
 * advertised, it suggests field_external_url, and the parent's existing
 * sources are preserved (the subclass adds, never replaces).
 *
 * Pure unit test — no Drupal kernel. The feeds_ical IcalParser parent is
 * stubbed via tests/fixtures/IcalParserStub.php (loaded by the bootstrap), so
 * the REAL IcalUrlParser logic runs against a controllable parent.
 *
 * @group cd_feeds_ical_url
 * @coversDefaultClass \Drupal\cd_feeds_ical_url\Feeds\Parser\IcalUrlParser
 */
class IcalUrlParserTest extends TestCase {

  private IcalUrlParser $parser;

  protected function setUp(): void {
    parent::setUp();
    $this->parser = new IcalUrlParser();
  }

  /**
   * The `url` source is added with the expected label.
   *
   * @covers ::getMappingSources
   */
  public function testAddsUrlSource(): void {
    $sources = $this->parser->getMappingSources();
    $this->assertArrayHasKey('url', $sources, 'A `url` mapping source must be advertised.');
    $this->assertSame('URL', $sources['url']['label']);
  }

  /**
   * The `url` source suggests field_external_url as its mapping target.
   *
   * This is the load-bearing assertion — it's what wires VEVENT URL →
   * field_external_url in the Feeds mapping UI/config.
   *
   * @covers ::getMappingSources
   */
  public function testUrlSourceSuggestsFieldExternalUrl(): void {
    $sources = $this->parser->getMappingSources();
    $this->assertSame(
      ['field_external_url'],
      $sources['url']['suggestions']['targets'],
      'The url source must suggest the field_external_url target.'
    );
  }

  /**
   * The subclass ADDS the url source without dropping the parent's sources.
   *
   * @covers ::getMappingSources
   */
  public function testPreservesParentSources(): void {
    $sources = $this->parser->getMappingSources();
    foreach (['summary', 'dtstart', 'dtend'] as $parent_source) {
      $this->assertArrayHasKey(
        $parent_source,
        $sources,
        "Parent source `{$parent_source}` must be preserved."
      );
    }
  }

}
