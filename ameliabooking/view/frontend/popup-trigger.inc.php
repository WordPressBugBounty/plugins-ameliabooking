<?php
/**
 * @copyright © Melograno Ventures. All rights reserved.
 * @licence   See LICENCE.md for license details.
 */

?>

<script>
  // * A popup trigger is clickable as soon as it is rendered, but public.js runs only after its chunks
  // * have loaded, which on a slow connection takes seconds. Clicks on a trigger are held here from the
  // * start, the button shows a loading state, and public.js replays the click once the popup is mounted
  if (typeof window.ameliaPopupTriggerClicks === 'undefined') {
    window.ameliaPopupTriggerClicks = {pending: {}, ready: {}};

    (function () {
      var style = document.createElement('style');

      style.textContent =
        '.amelia-popup-trigger-loading{cursor:progress!important;animation:amelia-popup-trigger-loading .8s ease-in-out infinite alternate}' +
        '@keyframes amelia-popup-trigger-loading{to{opacity:.5}}' +
        '@media (prefers-reduced-motion:reduce){.amelia-popup-trigger-loading{animation:none;opacity:.5}}';

      document.head.appendChild(style);

      document.addEventListener('click', function (e) {
        if (typeof window.ameliaShortcodeDataTriggered === 'undefined') {
          return;
        }

        window.ameliaShortcodeDataTriggered.forEach(function (data) {
          if (!data.in_dialog) {
            return;
          }

          var buttons = data.trigger_type === 'class'
            ? Array.prototype.slice.call(document.getElementsByClassName(data.trigger))
            : [document.getElementById(data.trigger)];

          var button = buttons.find(function (btn) {
            return btn && btn.contains(e.target);
          });

          if (!button) {
            return;
          }

          // * Popup triggers only open the popup, their link is never followed
          e.preventDefault();

          if (window.ameliaPopupTriggerClicks.ready[data.counter] || !e.isTrusted) {
            return;
          }

          e.stopPropagation();

          window.ameliaPopupTriggerClicks.pending[data.counter] = button;

          button.classList.add('amelia-popup-trigger-loading');
          button.setAttribute('aria-busy', 'true');
        });
      }, true);
    })();
  }
</script>
