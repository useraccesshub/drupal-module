# Changelog

## User Access Hub 8.x-2.0, unreleased

- The 8.x-2.x line: the same as 3.0.0 for every Drupal 8 core, 8.0 to 8.9, on PHP 7.0 or later.
- Bridges for what earlier cores lack: the time service (Drupal 8.3), the messenger (8.5), the module and theme extension lists (8.6), `UserInterface::USERNAME_MAX_LENGTH` (8.3), a controller's `getLogger()` (8.1) and the SameSite=None cookie attribute, which Symfony releases before late 3.4 can't set.
- Sign-in redirects are `LocalRedirectResponse`s, which core sends as they are: Drupal 8.5's Symfony can't parse the state cookie's SameSite=None back from a plain redirect's headers.
- `core: 8.x` with `core_version_requirement: ^8`, so Drupal 9 doesn't install it.
- Tested with the PHPUnit suite on Drupal 8.8 and 8.9, and with User Access Hub's end-to-end journey on 8.0 to 8.7, all with Drush 8.

## User Access Hub 3.0.0, unreleased

- The 3.0 line: the same as 3.1.0 for Drupal 8.8 to 9, on PHP 7.0.8 or later.
- PHP 7.0 syntax: no void or nullable types, constant visibility or `[]` destructuring.
- Symfony 3.4 (Drupal 8): the session check takes a `GetResponseEvent`, and the sign-in state cookie is built with `new Cookie()`.
- `drush uah:disconnect` also works on Drush 8, from `useraccesshub.drush.inc`.
- Drupal 8.8 has no `Connection::condition()`, so the People filter builds its condition with `new Condition()` there.
- Tested on Drupal 8.8, 8.9, 9.0 and 9.5, with Drush 8 (on 8.8), 10 and 11.
- No drupal.org GitLab CI on this line: its templates don't test Drupal 8 or 9. The project's own CI on GitHub does.
- Tests need PHP 7.1 (Drupal 9's PHPUnit wants `setUp(): void`).

## User Access Hub 3.1.0, unreleased

- The 3.1 line: the same as 3.2.0 for Drupal 9 and 10, on PHP 7.3 or later.
- `drush uah:disconnect` is declared in `drush.services.yml` for Drush 10 to 13, and Drupal 11's command and requirements classes are left out.
- New accounts' random passwords come from `Crypt` rather than the `password_generator` service (Drupal 9.1), and the copy button doesn't need `core/once` (Drupal 9.2).
- Works on Drupal 9.0: service aliases in their long form, the People filter's database injected, and the session check asks for the master request where Symfony 4.4 has no main one.
- Tested on Drupal 9.0, 9.5, 10.0 and 10.6, with Drush 10 to 13.

## User Access Hub 3.2.0, unreleased

- The 3.2 line: the same as 3.3.0 for Drupal 10 and 11, on PHP 8.1 or later.
- The settings forms save themselves (no `#config_target` before Drupal 10.2), and the views filter has an annotation for Drupal 10.0 to 10.2.

## User Access Hub 3.3.0, unreleased

- The 3.3 line: User Access Hub's version 2 protocol for Drupal 11 and 12, on PHP 8.3 or later.
- When logins are stopped in the hub (the emergency stop), everyone who logged in through it is logged out of the site. Local accounts and one-time links aren't affected.
- Removed version 1's on/off switch, API key, public key, handshake endpoint and drush commands, default role, "allow local login", matching by email alone and the hard-coded hub address.
- The permission is now *Administer User Access Hub* (`administer user access hub`).

## User Access Hub 1.0.11, 2024-XX-XX

- Added documentation for overriding configuration.

## User Access Hub 1.0.10, 2024-04-18

- Added phpstan and config file, fixed some phpcs issues.
- Added two drush commands to enable and disable the handshake endpoint.

## User Access Hub 1.0.10, 2024-04-07

- Added /spoke/api/packages endpoint to allow the hub to pull core/module/theme data.
- Issue #3435299 - Automated Drupal 11 compatibility fixes for useraccesshub.

## User Access Hub 1.0.9, 2024-03-21

- Issue #3432810 - Cannot de-select roles
- Issue #3432873 - Default role is set to 'authenticated' and should not be set during installation.

## User Access Hub 1.0.8, 2024-03-07

- Issue #3426216 - Prevent locked roles from being selected as default

## User Access Hub 1.0.7, 2024-01-29

- Issue #3417916 - Unable to login after update.

## User Access Hub 1.0.6, 2024-01-29

- Issue #3417916 - Unable to login after update.

## User Access Hub 1.0.5, 2024-01-25

- Issue #3415643 - Roles endpoint should accept POST rather than GET
- Issue #3415644 - Add time validation on roles endpoint

## User Access Hub 1.0.4, 2023-12-03

- Added a default role configuration option.
- Added a redirect URL configuration option.
- Minor documentation fixes.

## User Access Hub 1.0.3, 2023-12-02

- Routes had wrong permissions.

## User Access Hub 1.0.2, 2023-12-02

- Re-added support for Drupal 9.

## User Access Hub 1.0.1, 2023-11-28

- Useracceshub UI sends multiple roles, updated the module to accept them.

## User Access Hub 1.0.0, 2023-09-19

- Initial port of the Drupal Admin module (https://www.drupal.org/project/drupal_admin)
