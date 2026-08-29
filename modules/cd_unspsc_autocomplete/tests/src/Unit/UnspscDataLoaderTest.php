<?php

declare(strict_types=1);

namespace Drupal\Tests\cd_unspsc_autocomplete\Unit;

use Drupal\cd_unspsc_autocomplete\UnspscDataLoader;
use PHPUnit\Framework\TestCase;

/**
 * A UnspscDataLoader whose dataset is injected, so match() can be exercised
 * without the module file / cache backend / Drupal container.
 */
class FixtureUnspscDataLoader extends UnspscDataLoader {

  /**
   * @param array<int, array{code: string, title: string, description: string}> $fixture
   */
  public function __construct(private readonly array $fixture) {
    // Bypass the ModuleExtensionList + cache deps for a pure unit test.
  }

  public function all(): array {
    return $this->fixture;
  }

}

/**
 * Unit tests for UnspscDataLoader::match() (#106 item 8).
 *
 * Pins the search contract across the four UNSPSC levels: code-prefix ranks
 * before title-substring, case-insensitive, empty-query → nothing, limit
 * respected. Pure unit test — dataset injected via FixtureUnspscDataLoader.
 *
 * @group cd_unspsc_autocomplete
 * @coversDefaultClass \Drupal\cd_unspsc_autocomplete\UnspscDataLoader
 */
class UnspscDataLoaderTest extends TestCase {

  private const FIXTURE = [
    ['code' => '43000000', 'title' => 'Information Technology Broadcasting and Telecommunications', 'description' => 'Segment'],
    ['code' => '43200000', 'title' => 'Components for information technology', 'description' => 'Family'],
    ['code' => '43211500', 'title' => 'Computers', 'description' => 'Class'],
    ['code' => '43211503', 'title' => 'Notebook computers', 'description' => 'Commodity'],
    ['code' => '43211507', 'title' => 'Desktop computers', 'description' => 'Commodity'],
    ['code' => '10000000', 'title' => 'Live Plant and Animal Material', 'description' => 'Segment'],
    ['code' => '81000000', 'title' => 'Engineering and Research and Technology Based Services', 'description' => 'Segment'],
  ];

  private function loader(): FixtureUnspscDataLoader {
    return new FixtureUnspscDataLoader(self::FIXTURE);
  }

  /**
   * A numeric query matches by code prefix across levels.
   *
   * @covers ::match
   */
  public function testMatchesByCodePrefix(): void {
    $codes = array_column($this->loader()->match('432'), 'code');
    $this->assertContains('43200000', $codes);
    $this->assertContains('43211500', $codes);
    $this->assertContains('43211503', $codes);
    // Codes not starting with 432 are excluded.
    $this->assertNotContains('10000000', $codes);
    $this->assertNotContains('43000000', $codes);
  }

  /**
   * A text query matches by case-insensitive title substring.
   *
   * @covers ::match
   */
  public function testMatchesByTitleSubstringCaseInsensitive(): void {
    $titles = array_column($this->loader()->match('computer'), 'title');
    $this->assertContains('Computers', $titles);
    $this->assertContains('Notebook computers', $titles);

    $titlesUpper = array_column($this->loader()->match('COMPUTER'), 'title');
    $this->assertContains('Computers', $titlesUpper);
  }

  /**
   * Code-prefix matches rank before title-substring matches.
   *
   * @covers ::match
   */
  public function testCodeMatchesRankBeforeTitleMatches(): void {
    // "43211503" is a code prefix of exactly one entry → it must lead.
    $results = $this->loader()->match('43211503');
    $this->assertNotEmpty($results);
    $this->assertSame('43211503', $results[0]['code']);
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
    // Several fixture titles contain "and"/"e"; cap at 2.
    $this->assertLessThanOrEqual(2, count($this->loader()->match('e', 2)));
  }

}
