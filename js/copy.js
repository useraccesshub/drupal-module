/**
 * @file
 * Copy buttons on the User Access Hub settings pages.
 */

((Drupal) => {
  Drupal.behaviors.useraccesshubCopy = {
    attach(context) {
      // Not core/once, which Drupal 9.0 and 9.1 don't have.
      context.querySelectorAll('.useraccesshub-copy').forEach(
        (button) => {
          if (button.dataset.useraccesshubCopy) {
            return;
          }
          button.dataset.useraccesshubCopy = 'attached';
          const target = button.parentElement.querySelector(
            '.useraccesshub-site-id',
          );
          if (!target || !navigator.clipboard) {
            return;
          }
          button.hidden = false;
          button.addEventListener('click', () => {
            navigator.clipboard
              .writeText(target.textContent.trim())
              .then(() => {
                button.textContent = Drupal.t('Copied');
              });
          });
        },
      );
    },
  };
})(Drupal);
