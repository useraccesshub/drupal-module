/**
 * @file
 * The copy button on the User Access Hub settings pages.
 */

(function (Drupal) {
  'use strict';

  Drupal.behaviors.useraccesshubCopy = {
    attach: function (context) {
      var buttons = (context.querySelectorAll ? context : document).querySelectorAll('.useraccesshub-copy');
      Array.prototype.forEach.call(buttons, function (button) {
        if (button.getAttribute('data-useraccesshub-copy')) {
          return;
        }
        button.setAttribute('data-useraccesshub-copy', 'attached');
        var target = button.parentNode.querySelector('.useraccesshub-site-id');
        if (!target || !navigator.clipboard) {
          return;
        }
        button.hidden = false;
        button.addEventListener('click', function () {
          navigator.clipboard.writeText(target.textContent.trim()).then(function () {
            button.textContent = Drupal.t('Copied');
          });
        });
      });
    }
  };
})(Drupal);
