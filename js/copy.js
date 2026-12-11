/**
 * @file
 * Copy buttons on the User Access Hub settings pages.
 */

((Drupal, once) => {
  Drupal.behaviors.useraccesshubCopy = {
    attach(context) {
      once('useraccesshub-copy', '.useraccesshub-copy', context).forEach(
        (button) => {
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
})(Drupal, once);
