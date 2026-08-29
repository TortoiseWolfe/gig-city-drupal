/**
 * Calendar Subscribe disclosure enhancements.
 *
 * Three small behaviors on top of the native <details>/<summary>
 * dropdown that exposes the per-platform subscribe URLs:
 *
 *   1. Click-outside closes any open .cd-cal__subscribe-details. Native
 *      <details> only closes on summary-click or Esc-on-focused-summary,
 *      which doesn't match web-app dropdown expectations.
 *   2. Esc key closes any open dropdown from anywhere (not just when
 *      the summary itself has focus). Returns focus to the summary.
 *   3. Copy-to-clipboard button for the "Other calendar app" URL. The
 *      bare <code> with user-select:all still works for triple-click,
 *      but a single-click copy is much friendlier.
 *
 * Safety notes:
 *   - No MutationObservers. The May 13 cd-calendar-toolbar.js disaster
 *     used a self-triggering MutationObserver that saturated the main
 *     thread and blocked FullCalendar's grid render (reverted in
 *     commit 721d576). This file uses passive document-level event
 *     listeners only.
 *   - No DOM modifications inside .fc (FullCalendar's render subtree).
 *     All work is scoped to .cd-cal__subscribe-details and its
 *     descendants.
 *   - Event listeners attach once at script load. If a dropdown is
 *     added later (AJAX), the copy button won't be wired — acceptable
 *     since the page is server-rendered Twig and these dropdowns are
 *     never AJAX-injected.
 */
(function () {
  'use strict';

  function closeAllSubscribeDropdowns() {
    document.querySelectorAll('details.cd-cal__subscribe-details[open]').forEach(function (d) {
      d.open = false;
    });
  }

  // 1) Click outside any open dropdown closes it.
  document.addEventListener('click', function (e) {
    var target = e.target;
    document.querySelectorAll('details.cd-cal__subscribe-details[open]').forEach(function (d) {
      if (!d.contains(target)) {
        d.open = false;
      }
    });
  });

  // 2) Esc key closes any open dropdown.
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var anyOpen = document.querySelector('details.cd-cal__subscribe-details[open]');
    if (!anyOpen) return;
    closeAllSubscribeDropdowns();
    // Return focus to the summary so keyboard users keep a coherent
    // tab order after the dropdown closes.
    var summary = anyOpen.querySelector('summary');
    if (summary && typeof summary.focus === 'function') {
      summary.focus();
    }
  });

  // 3) Copy-to-clipboard buttons. Each button has class
  //    .cd-cal__subscribe-copy and data-target=<id-of-sibling-code>.
  document.querySelectorAll('.cd-cal__subscribe-copy').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var targetId = btn.getAttribute('data-target');
      var codeEl = targetId ? document.getElementById(targetId) : null;
      var url = codeEl ? codeEl.textContent.trim() : '';
      if (!url) return;
      var labelEl = btn.querySelector('.cd-cal__subscribe-copy-label');
      var originalLabel = labelEl ? labelEl.textContent : 'Copy';

      function showCopied() {
        if (!labelEl) return;
        labelEl.textContent = 'Copied!';
        btn.classList.add('cd-cal__subscribe-copy--success');
        setTimeout(function () {
          labelEl.textContent = originalLabel;
          btn.classList.remove('cd-cal__subscribe-copy--success');
        }, 1800);
      }

      function fallbackSelect() {
        // Clipboard API unavailable (insecure context, denied permission,
        // ancient browser) — select the URL text so the user can press
        // Ctrl+C / Cmd+C manually. Then nudge the label too.
        if (codeEl && window.getSelection) {
          var range = document.createRange();
          range.selectNodeContents(codeEl);
          var sel = window.getSelection();
          sel.removeAllRanges();
          sel.addRange(range);
        }
        if (labelEl) {
          labelEl.textContent = 'Select & copy';
          setTimeout(function () { labelEl.textContent = originalLabel; }, 1800);
        }
      }

      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(url).then(showCopied, fallbackSelect);
      }
      else {
        fallbackSelect();
      }
    });
  });
})();
