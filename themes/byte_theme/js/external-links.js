/**
 * Open external links in a new tab with rel="noopener".
 */
(function () {
  'use strict';
  document.addEventListener('DOMContentLoaded', function () {
    var hostname = window.location.hostname;
    document.querySelectorAll('a[href]').forEach(function (link) {
      try {
        var url = new URL(link.href);
        if (url.hostname && url.hostname !== hostname && url.protocol.startsWith('http')) {
          link.setAttribute('target', '_blank');
          link.setAttribute('rel', 'noopener');
        }
      } catch (e) {
        // skip invalid URLs
      }
    });
  });
})();
