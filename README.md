# User Access Hub

[User Access Hub](https://www.useraccesshub.com/) manages people and their roles across many sites. Connect this site once, then give people access from the hub: they log in here with **Log in with User Access Hub**, and the hub decides which roles they get.

- Documentation: <https://docs.useraccesshub.com/>
- Project page: <https://www.drupal.org/project/useraccesshub>
- Issue queue: <https://www.drupal.org/project/issues/useraccesshub>

## Versions

Each line of the module supports two Drupal core versions; Composer picks the newest line your core allows.

| Module | Drupal | PHP |
|---|---|---|
| 3.3.x | 11 and 12 | 8.3 or later |
| 3.2.x | 10 and 11 | 8.1 or later |
| 3.1.x | 9 and 10 | 7.3 or later |
| 3.0.x | 8.8 to 9 | 7.0 or later |
| 8.x-2.x | 8.0 to 8.7 | 7.0 or later |
| 7.x-2.x | 7 | 7.0 or later |
| 1.0.x, 7.x-1.x | 7, 9, 10 and 11 | Unsupported: they use User Access Hub's version 1 protocol, which is switched off. |

The 7.x-2.x and 8.x-2.x releases are on [GitHub](https://github.com/useraccesshub/drupal-module/releases); the others are on drupal.org.

Version 2 of the protocol has no upgrade path for the connection: after updating from 1.x, run the database updates and connect the site again. The managed roles and the after-login path are kept.

## Requirements

- PHP's OpenSSL extension, to check the hub's signatures.
- A User Access Hub account.

## Installation

Download the zip from GitHub and unzip it into `modules` (see [Installing modules](https://www.drupal.org/docs/extending-drupal/installing-modules)), then go to **Configuration › People › User Access Hub**. The settings need the restricted permission *Administer User Access Hub*.

## Maintainers

- Scott Joudry - [slydevil](https://www.drupal.org/u/slydevil)
