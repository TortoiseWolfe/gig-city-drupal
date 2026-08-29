/**
 * Anchor scroll-offset — keep in-page (#anchor) jumps clear of the sticky nav.
 *
 * The problem (#212, the client "anchors are overshooting like Eduity"):
 * `.sticky-nav` is `position: sticky; top: 0` and its rendered height VARIES by
 * page — on the homepage it's ~190px (announcements banner + navbar + breadcrumb),
 * on a bare interior page it's ~72–120px. The old fix hard-coded
 * `scroll-margin-top: 80px` across five component CSS files (cd-section,
 * cd-app-gallery, cd-mini-card-grid, cd-benefits-grid, cd-prejoin-form) plus
 * `6rem` on span.anchor — all SMALLER than the real sticky height, so a jump
 * lands with the target tucked under the nav. A single hard number can't be
 * right for every page because the sticky height isn't constant.
 *
 * The fix: measure `.sticky-nav`'s real height and set `scroll-padding-top` on
 * the scroll container (<html>) to match, plus a small gap. `scroll-padding-top`
 * on the scroll root governs where EVERY anchor target lands (native smooth
 * scroll already honours it), so this replaces the scattered per-component
 * scroll-margins with one correct, page-aware value.
 *
 * Safety notes (mirror js/code-copy.js):
 *   - No MutationObserver. One DOMContentLoaded measure + a debounced resize
 *     handler (the sticky height changes at the md breakpoint / when the banner
 *     wraps). The banner is a server-rendered block, never AJAX-injected.
 *   - Idempotent: recomputes the same value; setting the CSS var is cheap.
 *   - Degrades safely: if `.sticky-nav` is absent, does nothing (the CSS
 *     fallback below keeps a sane default).
 */
(function () {
  'use strict';

  var GAP = 16; // px breathing room below the sticky nav

  function setOffset() {
    var nav = document.querySelector('.sticky-nav');
    if (!nav) {
      return;
    }
    var h = Math.round(nav.getBoundingClientRect().height);
    if (h > 0) {
      // Governs where in-page anchor jumps land, site-wide, on the scroll root.
      document.documentElement.style.scrollPaddingTop = (h + GAP) + 'px';
      // Also expose as a var for any CSS that wants it (e.g. scroll-margin on
      // targets that aren't reached via the scroll root).
      document.documentElement.style.setProperty('--sticky-nav-height', h + 'px');
    }
  }

  var resizeTimer = null;
  function onResize() {
    if (resizeTimer) {
      window.clearTimeout(resizeTimer);
    }
    resizeTimer = window.setTimeout(setOffset, 150);
  }

  document.addEventListener('DOMContentLoaded', setOffset);
  // Fonts/images can change the banner/nav height after DOMContentLoaded.
  window.addEventListener('load', setOffset);
  window.addEventListener('resize', onResize);
})();
