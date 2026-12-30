# Changelog

## User Access Hub 7.x-2.0, unreleased

- Version 2 of User Access Hub's protocol, for Drupal 7 on PHP 7.0 or later: the 3.x lines' features, except the hub filter on the People list.
- Connect with a button, approved in the hub: no API key or public key on the site. The site checks tokens against the hub's published keys.
- Log in with User Access Hub on the login page and block; accounts are linked to hub users, converted by email or created, with only the managed roles changed.
- A session guard for linked accounts: hub sessions end after the Login tab's length; a one-time login link (`drush uli`) is break-glass for an hour. No password logins or reset emails for linked accounts.
- The hub's signed endpoints under `/spoke/api/`: verify, roles, notifications, packages and logout.
- When logins are stopped in the hub (the emergency stop), everyone who logged in through it is logged out of the site. Local accounts and one-time links aren't affected.
- Checks on the Connection tab and the Status report, run hourly on cron; settings changes, logins and account changes in Recent log messages.
- Disconnect, and `drush uah-disconnect`, ask what happens to the linked accounts.
- Removed: the handshake endpoint, its Drush commands, the default role and the API key.
- Tested with SimpleTest on Drupal 7.103, PHP 7.0 and 8.3.

## User Access Hub 7.x-1.6, 2024-XX-XX

- Added documentation for overriding configuration.

## User Access Hub 7.x-1.5, 2024-04-18

- Added two drush commands to enable and disable the handshake endpoint.

## User Access Hub 7.x-1.4, 2024-04-07

- Added /spoke/api/packages endpoint to allow the hub to pull core/module/theme data.

## User Access Hub 7.x-1.3, 2024-03-07

- Issue #3426216 - Prevent locked roles from being selected as default

## User Access Hub 7.x-1.2, 2024-01-29

- Typo on endpoint domain.

## User Access Hub 7.x-1.1, 2024-01-25

- Issue #3416971: Unable to login
- Issue #3415644: Add time validation on roles endpoint
- Issue #3415643: Roles endpoint should accept POST rather than GET

## User Access Hub 7.x-1.0, 2023-12-03

- Initial port of the D9/10 version of the module.
