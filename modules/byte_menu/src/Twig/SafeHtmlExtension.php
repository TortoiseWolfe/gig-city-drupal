<?php

declare(strict_types=1);

namespace Drupal\byte_menu\Twig;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Render\Markup;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Bounded-allowlist Twig filters for cd-* SDC component inputs.
 *
 * Replaces `|raw` on inputs whose schema advertises "HTML allowed".
 * Wraps Drupal core's Xss::filter(); see tests/e2e/twig-filters.spec.ts
 * for end-to-end verification.
 *
 * Lives in byte_menu (module) rather than byte_theme (theme) because
 * Drupal SDC builds its own Twig environment off the core container —
 * theme-level twig.extension services don't reach it.
 */
class SafeHtmlExtension extends AbstractExtension {

  /**
   * Inline tag allowlist — for headings, labels, statistical claims.
   */
  private const INLINE_TAGS = [
    'em', 'strong', 'b', 'i', 'u', 'br', 'sup', 'sub', 'span',
  ];

  /**
   * Text allowlist — inline + structural tags for body fields.
   */
  private const TEXT_TAGS = [
    'em', 'strong', 'b', 'i', 'u', 'br', 'sup', 'sub', 'span',
    'p', 'ul', 'ol', 'li', 'blockquote', 'a', 'h2', 'h3', 'h4', 'h5', 'h6',
  ];

  public function getFilters(): array {
    return [
      new TwigFilter('cd_inline_html', [$this, 'inlineHtml'], ['is_safe' => ['html']]),
      new TwigFilter('cd_text_html', [$this, 'textHtml'], ['is_safe' => ['html']]),
      new TwigFilter('cd_external_links', [$this, 'externalLinks'], ['is_safe' => ['html']]),
      // NOTE: deliberately NO 'is_safe' => ['html']. The return value is a
      // bare URL placed inside an href="…" attribute; it must keep flowing
      // through Twig's normal autoescaping. Marking it html-safe would tell
      // Twig to skip escaping and would REINTRODUCE an injection vector
      // (e.g. a " breaking out of the attribute). This filter only strips
      // dangerous PROTOCOLS; attribute-context escaping stays Twig's job.
      new TwigFilter('cd_safe_href', [$this, 'safeHref']),
    ];
  }

  // RETURN TYPE INCLUDES string, and that is not sloppiness.
  //
  // Markup::create() returns a bare '' for an empty string rather than a
  // MarkupInterface, as a documented optimisation. So declaring only
  // MarkupInterface makes these filters THROW on any empty or null value:
  //
  //   SafeHtmlExtension::inlineHtml(): Return value must be of type
  //   Drupal\Component\Render\MarkupInterface, string returned
  //
  // Found 2026-08-28 while fixing #342. Canvas renders the blog card content
  // template with no entity in context, heading_text arrives NULL, and this
  // filter turned that into a fatal that failed the whole recipe. The same
  // fatal was reachable any time a cd-* prop was simply empty.
  //
  // Returning '' is correct and safe: an empty string needs no markup wrapper,
  // and Twig autoescaping treats it identically.
  public function inlineHtml(string|null $value): MarkupInterface|string {
    return Markup::create(Xss::filter((string) $value, self::INLINE_TAGS));
  }

  public function textHtml(string|null $value): MarkupInterface|string {
    return Markup::create(Xss::filter((string) $value, self::TEXT_TAGS));
  }

  /**
   * Strips dangerous protocols (javascript:, vbscript:, data:, …) from a URL
   * destined for an href/src attribute on a cd-* SDC component.
   *
   * cd-* components (cd-hero, cd-feature-grid, cd-mini-card-grid) render
   * author-supplied href props directly into <a href="…">. Without this,
   * an input of `javascript:alert(1)` would render a clickable XSS vector.
   * Wraps Drupal core's UrlHelper::stripDangerousProtocols(), the same
   * helper Drupal uses for link field URLs.
   *
   * Returns a plain string (NOT Markup) so Twig still autoescapes it in the
   * attribute context — see the getFilters() note on why is_safe is absent.
   */
  public function safeHref(string|null $value): string {
    return UrlHelper::stripDangerousProtocols((string) $value);
  }

  /**
   * Post-processes rendered HTML so every external <a href="https?://…">
   * opens in a new tab with rev-tabnabbing protection.
   *
   * "External" = the link host doesn't match the current request host.
   * Internal links (relative or same-host absolute) are left untouched.
   * Existing target/rel attributes on a matched link are stripped and
   * replaced — this is a deliberate choice so `target="_self"` in
   * authored content can't override the policy.
   *
   * Defense in depth with themes/byte_theme/js/external-links.js (the
   * site-wide DOMContentLoaded scanner). The JS scanner has a brief
   * window between page-render and DOMContentLoaded where a fast click
   * can still navigate the existing tab; this filter rewrites the HTML
   * server-side so target=_blank is in the markup before delivery.
   *
   * Per the client's May 13 review (#64): "the even links looks like plain
   * text and they should open in a new tab, not cause the active tab
   * to leave the website." Applied in node--event--full.html.twig to
   * content.body so rich-text body links get the right attrs.
   */
  public function externalLinks(string|MarkupInterface|null $value): MarkupInterface {
    $html = (string) $value;
    if ($html === '') {
      return Markup::create('');
    }
    $host = \Drupal::request()->getHost();

    $rewritten = preg_replace_callback(
      '/<a\b([^>]*?)\bhref="(https?:\/\/[^"]+)"([^>]*)>/i',
      function (array $m) use ($host): string {
        [$_, $pre, $href, $post] = $m;
        $parsed_host = parse_url($href, PHP_URL_HOST) ?: '';
        // Same-host (case-insensitive) links keep their original markup.
        if (strcasecmp($parsed_host, $host) === 0) {
          return $m[0];
        }
        // Strip any existing target/rel from the pre+post attribute soup
        // so we don't end up with duplicate attrs after re-adding ours.
        $attrs = preg_replace('/\s+(target|rel)="[^"]*"/i', '', $pre . $post);
        $attrs = trim($attrs);
        return '<a ' . ($attrs !== '' ? $attrs . ' ' : '')
          . 'href="' . $href . '" target="_blank" rel="noopener noreferrer">';
      },
      $html
    );
    return Markup::create($rewritten ?? $html);
  }

}
