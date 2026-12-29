# User Access Hub

[User Access Hub](https://www.useraccesshub.com/) manages people and their roles across many sites. Connect this site once, then give people access from the hub: they log in here with **Log in with User Access Hub**, and the hub decides which roles they get.

- Documentation: <https://docs.useraccesshub.com/>
- Project page: <https://www.drupal.org/project/useraccesshub>
- Issue queue: <https://www.drupal.org/project/issues/useraccesshub>

## Versions

This is the 7.x-2.x line, for Drupal 7 on PHP 7.0 or later. The 3.x and 8.x-2.x lines are for later cores.

Releases are on [GitHub](https://github.com/useraccesshub/drupal-module/releases): drupal.org doesn't take Drupal 7 releases any more.

7.x-1.x used User Access Hub's version 1 protocol, which is switched off. Version 2 has no upgrade path for the connection: after updating from 7.x-1.x, run the database updates and connect the site again. The managed roles and the after-login path are kept.

## Requirements

- PHP's OpenSSL extension, to check the hub's signatures.
- Clean URLs, with the site at the root of its address: the hub sends logins to `/spoke/sso` and calls `/spoke/api/`.
- A User Access Hub account.

## Installation

Download the zip from GitHub and unzip it into `sites/all/modules` (see [Installing modules](https://www.drupal.org/docs/7/extend/installing-modules)), then go to **Configuration › People › User Access Hub**. The settings need the restricted permission *Administer User Access Hub*.

1. On **Managed roles**, tick the roles the hub may give. Only this site can change the list.
2. On **Connection**, click **Connect to User Access Hub**. A group owner approves the site in the hub.
3. On **Login**, choose the longest login session and where people go after logging in.

The Connection tab and the Status report show the connection's checks, which run hourly on cron.

## Settings in settings.php

The settings are variables, so an environment can override them:

```php
$conf['useraccesshub_roles'] = ['4', '5'];
$conf['useraccesshub_session_lifetime'] = 43200;
$conf['useraccesshub_redirect'] = '/user';
```

Managed roles are role IDs, as strings: Drupal 7 role names can change.

## Disconnecting

**Disconnect**, on the Connection tab, asks what happens to the accounts linked to the hub: keep them as normal accounts, block them, or delete them, their content attributed to Anonymous. On the command line:

```bash
drush uah-disconnect --accounts=block
```

Drupal 7 doesn't run a disabled module's code, so disabling and uninstalling can't ask: the linked accounts stay as they are. Disconnect first to block or delete them.

## Maintainers

- Scott Joudry - [slydevil](https://www.drupal.org/u/slydevil)
