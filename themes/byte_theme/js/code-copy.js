/**
 * Copy-to-clipboard button for code blocks.
 *
 * Adds a small icon button to the top-right of every `pre > code` block so a
 * reader can copy a command in one click instead of selecting it by hand. The
 * tutorial blog series (and any future docs page) is full of copy-paste
 * commands, so this is a sitewide affordance attached from the `global`
 * library.
 *
 * Safety notes (mirrors js/calendar-subscribe.js):
 *   - No MutationObserver — a single DOMContentLoaded sweep. The page is
 *     server-rendered Twig; code blocks are never AJAX-injected. (The May 13
 *     cd-calendar-toolbar.js MutationObserver saturated the main thread —
 *     reverted in 721d576. Don't reintroduce that pattern.)
 *   - Idempotent: skips any <pre> already wrapped, so re-runs are harmless.
 *   - Feature-detects navigator.clipboard; falls back to a hidden textarea +
 *     execCommand('copy') for older/insecure-context browsers, and if both
 *     fail the button is simply not added (no broken control).
 */
(function () {
  'use strict';

  var COPY_LABEL = 'Copy code';
  var DONE_LABEL = 'Copied!';

  var SVG_NS = 'http://www.w3.org/2000/svg';

  // Build the inline SVG icons with DOM methods (no innerHTML — the strings are
  // all constant, but createElementNS keeps this XSS-free by construction and
  // is the correct namespace for SVG anyway). Each call returns a fresh node.
  function svgIcon(children) {
    var svg = document.createElementNS(SVG_NS, 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('width', '16');
    svg.setAttribute('height', '16');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '2');
    svg.setAttribute('stroke-linecap', 'round');
    svg.setAttribute('stroke-linejoin', 'round');
    svg.setAttribute('aria-hidden', 'true');
    children.forEach(function (spec) {
      var el = document.createElementNS(SVG_NS, spec.tag);
      Object.keys(spec.attrs).forEach(function (k) {
        el.setAttribute(k, spec.attrs[k]);
      });
      svg.appendChild(el);
    });
    return svg;
  }

  function iconCopy() {
    return svgIcon([
      { tag: 'rect', attrs: { x: '9', y: '9', width: '13', height: '13', rx: '2', ry: '2' } },
      { tag: 'path', attrs: { d: 'M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1' } },
    ]);
  }

  function iconDone() {
    return svgIcon([{ tag: 'polyline', attrs: { points: '20 6 9 17 4 12' } }]);
  }

  function setIcon(btn, node) {
    while (btn.firstChild) {
      btn.removeChild(btn.firstChild);
    }
    btn.appendChild(node);
  }

  function canCopy() {
    return (
      (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') ||
      typeof document.execCommand === 'function'
    );
  }

  function copyText(text) {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      return navigator.clipboard.writeText(text);
    }
    // Fallback for non-secure contexts / older browsers.
    return new Promise(function (resolve, reject) {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'absolute';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      try {
        document.execCommand('copy') ? resolve() : reject();
      } catch (e) {
        reject(e);
      } finally {
        document.body.removeChild(ta);
      }
    });
  }

  function addButton(pre) {
    var code = pre.querySelector('code');
    if (!code) {
      return;
    }
    if (pre.classList.contains('cd-codeblock')) {
      return; // already processed
    }
    pre.classList.add('cd-codeblock');

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'cd-codeblock__copy';
    btn.setAttribute('aria-label', COPY_LABEL);
    btn.setAttribute('title', COPY_LABEL);
    setIcon(btn, iconCopy());

    btn.addEventListener('click', function () {
      // Copy the code's text, normalizing the trailing newline.
      var text = code.innerText.replace(/\n$/, '');
      copyText(text).then(
        function () {
          setIcon(btn, iconDone());
          btn.classList.add('is-copied');
          btn.setAttribute('aria-label', DONE_LABEL);
          btn.setAttribute('title', DONE_LABEL);
          window.setTimeout(function () {
            setIcon(btn, iconCopy());
            btn.classList.remove('is-copied');
            btn.setAttribute('aria-label', COPY_LABEL);
            btn.setAttribute('title', COPY_LABEL);
          }, 2000);
        },
        function () {
          // Silent no-op on failure — the code is still selectable by hand.
        }
      );
    });

    pre.appendChild(btn);
  }

  document.addEventListener('DOMContentLoaded', function () {
    if (!canCopy()) {
      return;
    }
    document.querySelectorAll('pre > code').forEach(function (code) {
      addButton(code.parentElement);
    });
  });
})();
