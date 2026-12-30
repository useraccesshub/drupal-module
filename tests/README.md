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

Shared helpers (`FakeHub`, `FakeTime`, `SessionRowsTrait`) live in `tests/src/Traits`, as on the
3.2 line: before Drupal 10.3, core's test bootstrap registers only the suite
folders and `Traits` for a module's tests.

## Static analysis

From the module's directory:

```sh
vendor/bin/phpstan analyse -c phpstan.neon
vendor/bin/phpcs --standard=phpcs.xml.dist
```
