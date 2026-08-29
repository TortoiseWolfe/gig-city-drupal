<?php

declare(strict_types=1);

namespace Drupal\Tests\byte_menu\Unit;

use Drupal\byte_menu\Twig\SafeHtmlExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the cd-* safe-HTML Twig filters (#104 finding 5).
 *
 * Covers the XSS-surface filters that had no test before:
 *   - cd_safe_href  (safeHref)   — strips dangerous URL protocols (#104 f3)
 *   - cd_inline_html (inlineHtml) — inline-tag allowlist
 *   - cd_text_html  (textHtml)   — text-tag allowlist
 *
 * These run as plain unit tests (no Drupal kernel): UrlHelper and Xss are
 * Drupal\Component utilities resolvable straight from the Composer autoloader
 * (the test bootstrap loads vendor/autoload.php). externalLinks() is NOT
 * covered here because it calls \Drupal::request(), which needs a container —
 * that one belongs in a KernelTest, out of scope for this pure-unit pass.
 *
 * @group byte_menu
 * @coversDefaultClass \Drupal\byte_menu\Twig\SafeHtmlExtension
 */
class SafeHtmlExtensionTest extends TestCase {

  private SafeHtmlExtension $extension;

  protected function setUp(): void {
    parent::setUp();
    $this->extension = new SafeHtmlExtension();
  }

  /**
   * The three cd-* filters are registered with the expected names.
   *
   * @covers ::getFilters
   */
  public function testRegistersFilters(): void {
    $names = array_map(
      static fn ($f) => $f->getName(),
      $this->extension->getFilters()
    );
    $this->assertContains('cd_inline_html', $names);
    $this->assertContains('cd_text_html', $names);
    $this->assertContains('cd_external_links', $names);
    $this->assertContains('cd_safe_href', $names);
  }

  /**
   * safeHref strips dangerous protocols from a URL destined for an href.
   *
   * @covers ::safeHref
   */
  #[DataProvider('dangerousHrefProvider')]
  public function testSafeHrefStripsDangerousProtocols(string $input): void {
    $out = $this->extension->safeHref($input);
    $this->assertDoesNotMatchRegularExpression(
      '/^\s*(javascript|vbscript|data)\s*:/i',
      $out,
      "safeHref must strip the dangerous protocol from: {$input}"
    );
  }

  public static function dangerousHrefProvider(): array {
    return [
      'javascript' => ['javascript:alert(1)'],
      'mixed-case javascript' => ['JaVaScRiPt:alert(1)'],
      'vbscript' => ['vbscript:msgbox(1)'],
      'data html' => ['data:text/html,<script>alert(1)</script>'],
    ];
  }

  /**
   * safeHref leaves legitimate URLs untouched.
   *
   * @covers ::safeHref
   */
  #[DataProvider('safeHrefProvider')]
  public function testSafeHrefPreservesLegitimateUrls(string $input): void {
    $this->assertSame($input, $this->extension->safeHref($input));
  }

  public static function safeHrefProvider(): array {
    // The cd-* components only ever take internal paths, absolute http(s)
    // URLs, and anchors — exactly what stripDangerousProtocols passes through
    // unchanged. (It also rewrites some non-web schemes like mailto:, but the
    // cd-* href props never carry those, so they're not asserted here.)
    return [
      'internal path' => ['/programs/facilitator-bank'],
      'https url' => ['https://example.com/x'],
      'http url' => ['http://example.com'],
      'anchor' => ['#contact'],
    ];
  }

  /**
   * safeHref tolerates null without erroring.
   *
   * @covers ::safeHref
   */
  public function testSafeHrefHandlesNull(): void {
    $this->assertSame('', $this->extension->safeHref(NULL));
  }

  /**
   * inlineHtml and textHtml must not FATAL on an empty or null value.
   *
   * Markup::create() returns a bare '' for an empty string rather than a
   * MarkupInterface, so a `: MarkupInterface` return type made these filters
   * throw a TypeError for any empty or null prop:
   *
   *   SafeHtmlExtension::inlineHtml(): Return value must be of type
   *   Drupal\Component\Render\MarkupInterface, string returned
   *
   * That is how #342 stayed broken after the SDC schema was fixed to allow
   * null: the schema accepted it and this filter then killed the render. It was
   * reachable any time a cd-* prop was simply empty, not only via Canvas.
   *
   * @covers ::inlineHtml
   * @covers ::textHtml
   * @dataProvider emptyish
   */
  public function testEmptyAndNullDoNotFatal(?string $value): void {
    $this->assertSame('', (string) $this->extension->inlineHtml($value));
    $this->assertSame('', (string) $this->extension->textHtml($value));
  }

  public static function emptyish(): array {
    return ['null' => [NULL], 'empty string' => ['']];
  }

  /**
   * inlineHtml keeps allowlisted inline tags and strips everything else.
   *
   * @covers ::inlineHtml
   */
  public function testInlineHtmlKeepsAllowedStripsDisallowed(): void {
    $out = (string) $this->extension->inlineHtml('<em>ok</em><strong>x</strong><script>bad()</script><p>nope</p>');
    $this->assertStringContainsString('<em>ok</em>', $out);
    $this->assertStringContainsString('<strong>x</strong>', $out);
    // <script> is stripped entirely (tag + the dangerous attribute surface).
    $this->assertStringNotContainsString('<script', $out);
    // <p> is NOT in the inline allowlist, so the tag is removed.
    $this->assertStringNotContainsString('<p>', $out);
  }

  /**
   * textHtml additionally allows structural tags (p, ul, li, a, h2…).
   *
   * @covers ::textHtml
   */
  public function testTextHtmlAllowsStructuralTags(): void {
    $out = (string) $this->extension->textHtml('<p>para</p><ul><li>item</li></ul><script>bad()</script>');
    $this->assertStringContainsString('<p>para</p>', $out);
    $this->assertStringContainsString('<li>item</li>', $out);
    $this->assertStringNotContainsString('<script', $out);
  }

}
