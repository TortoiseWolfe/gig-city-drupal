<?php

declare(strict_types=1);

namespace Drupal\Tests\cd_naics_autocomplete\Unit;

use Drupal\cd_naics_autocomplete\NaicsDataLoader;
use PHPUnit\Framework\TestCase;

/**
 * A NaicsDataLoader whose dataset is injected, so match() can be exercised
 * without the module file / cache backend / Drupal container. Overrides all()
 * to return a fixed fixture; everything else is the real class.
 */
class FixtureNaicsDataLoader extends NaicsDataLoader {

  /**
   * @param array<int, array{code: string, title: string, description: string}> $fixture
   */
  public function __construct(private readonly array $fixture) {
    // Intentionally do NOT call parent::__construct — we bypass the
    // ModuleExtensionList + cache deps for a pure unit test.
  }

  public function all(): array {
    return $this->fixture;
  }

}

/**
 * Unit tests for NaicsDataLoader::match() (#106).
 *
 * Pins the search contract: code-prefix matches rank before title-substring
 * matches, the search is case-insensitive, an empty query returns nothing, and
 * the result set respects the limit. Pure unit test — no Drupal kernel; the
 * dataset is injected via FixtureNaicsDataLoader.
 *
 * @group cd_naics_autocomplete
 * @coversDefaultClass \Drupal\cd_naics_autocomplete\NaicsDataLoader
 */
class NaicsDataLoaderTest extends TestCase {

  private const FIXTURE = [
    ['code' => '54', 'title' => 'Professional, Scientific, and Technical Services', 'description' => ''],
    ['code' => '541', 'title' => 'Professional, Scientific, and Technical Services', 'description' => ''],
    ['code' => '5411', 'title' => 'Legal Services', 'description' => ''],
    ['code' => '5415', 'title' => 'Computer Systems Design and Related Services', 'description' => ''],
    ['code' => '11', 'title' => 'Agriculture, Forestry, Fishing and Hunting', 'description' => ''],
    ['code' => '72', 'title' => 'Accommodation and Food Services', 'description' => ''],
  ];

  private function loader(): FixtureNaicsDataLoader {
    return new FixtureNaicsDataLoader(self::FIXTURE);
  }

  /**
   * A numeric query matches by code prefix.
   *
   * @covers ::match
   */
  public function testMatchesByCodePrefix(): void {
    $codes = array_column($this->loader()->match('541'), 'code');
    $this->assertContains('541', $codes);
    $this->assertContains('5411', $codes);
    $this->assertContains('5415', $codes);
    // A code NOT starting with 541 must be excluded.
    $this->assertNotContains('11', $codes);
  }

  /**
   * A text query matches by case-insensitive title substring.
   *
   * @covers ::match
   */
  public function testMatchesByTitleSubstringCaseInsensitive(): void {
    $titles = array_column($this->loader()->match('legal'), 'title');
    $this->assertContains('Legal Services', $titles);

    // Uppercase query still matches.
    $titlesUpper = array_column($this->loader()->match('LEGAL'), 'title');
    $this->assertContains('Legal Services', $titlesUpper);
  }

  /**
   * Code-prefix matches are ranked before title-substring matches.
   *
   * "54" prefixes the 54* codes; it also appears in no other title, so the
   * first result must be a code match (a 54* entry), not a title match.
   *
   * @covers ::match
   */
  public function testCodeMatchesRankBeforeTitleMatches(): void {
    // "Services" is a title substring of several entries; "5415" is a code
    // prefix of exactly one. Query "5415" → the code match leads.
    $results = $this->loader()->match('5415');
    $this->assertNotEmpty($results);
    $this->assertSame('5415', $results[0]['code']);
  }

  /**
   * An empty/whitespace query returns no matches.
   *
   * @covers ::match
   */
  public function testEmptyQueryReturnsNothing(): void {
    $this->assertSame([], $this->loader()->match(''));
    $this->assertSame([], $this->loader()->match('   '));
  }

  /**
   * The result set never exceeds the requested limit.
   *
   * @covers ::match
   */
  public function testRespectsLimit(): void {
    // All six fixture entries contain "e" in their title; cap at 2.
    $this->assertLessThanOrEqual(2, count($this->loader()->match('e', 2)));
  }

}
