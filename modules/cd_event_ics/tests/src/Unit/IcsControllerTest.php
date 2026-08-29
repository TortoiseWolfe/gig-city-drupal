<?php

declare(strict_types=1);

namespace Drupal\Tests\cd_event_ics\Unit;

use Drupal\cd_event_ics\Controller\IcsController;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Unit tests for IcsController's pure helpers (#148).
 *
 * Covers the RFC 5545 / response-shaping logic that the e2e calendar specs
 * exercise end-to-end but never assert in isolation:
 *   - escapeText()   — RFC 5545 TEXT escaping (the high-value correctness gap;
 *                      a stray comma/semicolon/newline corrupts a .ics feed)
 *   - respond()      — the iCalendar Content-Type / Content-Disposition headers
 *   - plainSummary() — body strip-tags + whitespace-collapse + 500-char clamp
 *
 * These three are pure logic (escapeText/respond) or take a single
 * NodeInterface (plainSummary), so they run as plain unit tests with no Drupal
 * kernel. They're private on the controller; we reach them via reflection
 * rather than refactoring the controller — keeping IcsController byte-for-byte
 * unchanged (no deploy risk). The route/feed plumbing (feed(), single(),
 * buildCalendar() which calls \Drupal::request()) needs a container and is
 * already covered by the calendar e2e specs — out of scope for this pure pass.
 *
 * @group cd_event_ics
 * @coversDefaultClass \Drupal\cd_event_ics\Controller\IcsController
 */
class IcsControllerTest extends TestCase {

  /**
   * Invoke a private method on a freshly-allocated IcsController.
   *
   * Uses newInstanceWithoutConstructor() so we don't drag in ControllerBase's
   * container dependencies — the helpers under test touch no instance state.
   */
  private function invokePrivate(string $method, array $args): mixed {
    $reflection = new \ReflectionClass(IcsController::class);
    $controller = $reflection->newInstanceWithoutConstructor();
    $m = $reflection->getMethod($method);
    $m->setAccessible(TRUE);
    return $m->invokeArgs($controller, $args);
  }

  /**
   * escapeText escapes the four RFC 5545 special sequences.
   *
   * @covers ::escapeText
   * @dataProvider escapeProvider
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('escapeProvider')]
  public function testEscapeText(string $input, string $expected): void {
    $this->assertSame($expected, $this->invokePrivate('escapeText', [$input]));
  }

  public static function escapeProvider(): array {
    return [
      'backslash' => ['a\\b', 'a\\\\b'],
      'semicolon' => ['a;b', 'a\\;b'],
      'comma' => ['a,b', 'a\\,b'],
      'unix newline' => ["line1\nline2", 'line1\\nline2'],
      'windows newline' => ["line1\r\nline2", 'line1\\nline2'],
      'plain text untouched' => ['Drupal Users Group', 'Drupal Users Group'],
      'backslash escaped before separators' => ['a\\;b', 'a\\\\\\;b'],
    ];
  }

  /**
   * respond() sets the iCalendar Content-Type, attachment filename + cache.
   *
   * @covers ::respond
   */
  public function testRespondHeaders(): void {
    /** @var \Symfony\Component\HttpFoundation\Response $response */
    $response = $this->invokePrivate('respond', ['BEGIN:VCALENDAR', 'events.ics']);
    $this->assertInstanceOf(Response::class, $response);
    $this->assertSame('BEGIN:VCALENDAR', $response->getContent());
    $this->assertSame('text/calendar; charset=utf-8', $response->headers->get('Content-Type'));
    $this->assertSame('attachment; filename="events.ics"', $response->headers->get('Content-Disposition'));
    // Symfony normalises Cache-Control directive order, so assert presence of
    // each directive rather than an exact string ("max-age=900, public").
    $cacheControl = $response->headers->get('Cache-Control');
    $this->assertStringContainsString('public', $cacheControl);
    $this->assertStringContainsString('max-age=900', $cacheControl);
  }

  /**
   * plainSummary returns '' when there's no body field or it's empty.
   *
   * @covers ::plainSummary
   */
  public function testPlainSummaryEmptyWhenNoBody(): void {
    $noField = $this->createMock(NodeInterface::class);
    $noField->method('hasField')->with('body')->willReturn(FALSE);
    $this->assertSame('', $this->invokePrivate('plainSummary', [$noField]));

    $emptyBody = $this->mockNodeWithBody('', TRUE);
    $this->assertSame('', $this->invokePrivate('plainSummary', [$emptyBody]));
  }

  /**
   * plainSummary strips tags and collapses whitespace.
   *
   * @covers ::plainSummary
   */
  public function testPlainSummaryStripsTagsAndCollapsesWhitespace(): void {
    $node = $this->mockNodeWithBody("<p>Hello   <strong>there</strong></p>\n\n<p>world</p>");
    $this->assertSame('Hello there world', $this->invokePrivate('plainSummary', [$node]));
  }

  /**
   * plainSummary clamps to 500 chars, appending an ellipsis.
   *
   * @covers ::plainSummary
   */
  public function testPlainSummaryTruncatesLongBody(): void {
    $node = $this->mockNodeWithBody(str_repeat('a', 600));
    $result = $this->invokePrivate('plainSummary', [$node]);
    // The controller clamps anything >500 chars to 497 + an ellipsis = 498,
    // keeping the result safely under the 500 ceiling.
    $this->assertSame(498, mb_strlen($result));
    $this->assertSame('…', mb_substr($result, -1));
    $this->assertSame(str_repeat('a', 497) . '…', $result);
  }

  /**
   * Build a NodeInterface mock whose body field reports the given value.
   *
   * IcsController reads the body as $node->get('body')->isEmpty() and
   * $node->get('body')->value. get() is typed to return FieldItemListInterface,
   * so the field has to be a mock of that interface (a plain stub would
   * TypeError against the return type). `->value` is a magic property on the
   * field item list, so it's stubbed via __get.
   */
  private function mockNodeWithBody(string $value, bool $isEmpty = FALSE): NodeInterface {
    $field = $this->createMock(FieldItemListInterface::class);
    $field->method('isEmpty')->willReturn($isEmpty);
    $field->method('__get')->with('value')->willReturn($value);

    $node = $this->createMock(NodeInterface::class);
    $node->method('hasField')->with('body')->willReturn(TRUE);
    $node->method('get')->with('body')->willReturn($field);
    return $node;
  }

}
