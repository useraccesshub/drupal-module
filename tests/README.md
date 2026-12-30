# Tests

Kernel and functional tests, run with Drupal core's PHPUnit setup from the
site's root:

```sh
SIMPLETEST_DB=mysql://db:db@db/db \
SIMPLETEST_BASE_URL=http://localhost \
BROWSERTEST_OUTPUT_DIRECTORY=$PWD/web/sites/simpletest/browser_output \
vendor/bin/phpunit -c web/core web/modules/contrib/useraccesshub/tests
```

The kernel tests run each service with a real database and no HTTP. The
functional tests go through real HTTP: the browser, cookies, redirects
and form posts.

## The fake hub

The functional tests never contact User Access Hub. `HubTestBase` points
the site at `https://api.hub.test` with the `UAH_HUB_URL` and
`UAH_WWW_URL` constants in `settings.php`, and enables the hidden
`useraccesshub_test` module. Its HTTP client middleware answers requests
to that host without the network:

- the key set at `/v1/hub/keys`;
- the connect exchange at `/v1/connect/exchange`, which accepts one code
  with the PKCE challenge the site sent.

`Traits/FakeHub` makes an RSA key for each test and signs what the hub signs:
SSO tokens and hub-to-site requests. A token from another `FakeHub`
stands in for a forgery.

Shared helpers (`FakeHub`, `FakeTime`, `LegacySchema`,
`SessionRowsTrait`) live in
`tests/src/Traits`: before Drupal 10.3, core's test bootstrap registers
only the suite folders and `Traits` for a module's tests.

## Drupal 8

The module's code is PHP 7.0, for Drupal 8.0 to 8.9; the tests are PHP
7.1 and run on Drupal 8.8 and 8.9. Earlier cores have no
`drupal/core-dev` and lock PHPUnit 4.8, older than the assertions the
tests use, so the journey test in User Access Hub's own end-to-end suite
covers Drupal 8.0 to 8.7: it connects a site, signs people in and blocks
them on each core.

Kernel tests call `installLegacySchema()` after `parent::setUp()`: it
installs the `sequences` and `key_value_expire` tables where the core's
system module still defines them. Drupal 8 rebuilds the session with the
container after an uninstall, so a kernel test checks the uninstall
warning in the log rather than the messenger.

The module bridges what Drupal 8.0 to 8.7 lack, each in one class:
`SystemClock` (the time service, Drupal 8.3), `Messages` (the messenger,
8.5), `Extensions` (the extension lists, 8.6) and `StateCookie`
(SameSite=None, which Symfony can set only from late 3.4 releases).

## Static analysis

From the module's directory:

```sh
vendor/bin/phpstan analyse -c phpstan.neon
vendor/bin/phpcs --standard=phpcs.xml.dist
```
