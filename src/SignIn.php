<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\Jwt\InvalidToken;
use Drupal\useraccesshub\Jwt\TokenVerifier;

/**
 * Logging in through the hub (sso-protocol.md §6).
 *
 * Starting keeps a state and nonce for 10 minutes and sets the state in a
 * cookie sent only to the SSO endpoint; the hub posts a signed token there
 * with the state. finish() checks both, verifies the token, applies the
 * changes it carries and gives the account to log in.
 */
final class SignIn {

  /**
   * The state cookie.
   */
  const COOKIE = 'useraccesshub_state';

  /**
   * How long a sign-in can take, in seconds.
   */
  const LIFETIME = 600;

  /**
   * Started sign-ins, by state.
   */
  const TABLE = 'useraccesshub_sso';

  /**
   * The SSO endpoint the hub posts to; the cookie is only sent there.
   */
  const SSO_PATH = '/spoke/sso';

  /**
   * The session value marking a session the hub created.
   */
  const SESSION_KEY = 'useraccesshub';

  /**
   * At most this many piggybacked changes are applied.
   */
  const MAX_CHANGES = 200;

  /**
   * A path on this site: one /, then no whitespace.
   */
  const PATH_PATTERN = '#^/(?![/\\\\])[^\s]*$#';

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The connector.
   *
   * @var \Drupal\useraccesshub\Connect\Connector
   */
  private $connector;

  /**
   * The verifier.
   *
   * @var \Drupal\useraccesshub\Jwt\TokenVerifier
   */
  private $verifier;

  /**
   * The accounts.
   *
   * @var \Drupal\useraccesshub\Accounts
   */
  private $accounts;

  /**
   * The settings.
   *
   * @var \Drupal\useraccesshub\Settings
   */
  private $settings;

  /**
   * The time.
   *
   * @var \Drupal\useraccesshub\ClockInterface
   */
  private $time;

  /**
   * The emergency stop.
   *
   * @var \Drupal\useraccesshub\Logouts
   */
  private $logouts;

  /**
   * Builds the sign-in.
   */
  public function __construct(Connection $connection, Connector $connector, TokenVerifier $verifier, Accounts $accounts, Settings $settings, ClockInterface $time, Logouts $logouts) {
    $this->connection = $connection;
    $this->connector = $connector;
    $this->verifier = $verifier;
    $this->accounts = $accounts;
    $this->settings = $settings;
    $this->time = $time;
    $this->logouts = $logouts;
  }

  /**
   * Starts a sign-in.
   *
   * @param string $origin
   *   This site's address.
   * @param mixed $returnTo
   *   The path asked for, from the request.
   *
   * @return array{url: string, state: string, expires: int}
   *   Where to send the browser, and the state cookie's value and expiry.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  public function start(string $origin, $returnTo): array {
    $this->assertAvailable($origin);
    $state = Base64Url::encode(random_bytes(32));
    $nonce = Base64Url::encode(random_bytes(32));
    $returnTo = $this->returnTo($returnTo);
    $expires = $this->time->getCurrentTime() + self::LIFETIME;
    db_insert(self::TABLE)->fields([
      'state' => $state,
      'nonce' => $nonce,
      'origin' => $origin,
      'return_to' => $returnTo,
      'expire' => $expires,
    ])->execute();
    $query = [
      'site' => $this->connection->siteId(),
      'origin' => $origin,
      'state' => $state,
      'nonce' => $nonce,
      'return_to' => $returnTo,
    ];
    return [
      'url' => $this->connection->wwwUrl() . '/sso?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
      'state' => $state,
      'expires' => $expires,
    ];
  }

  /**
   * Finishes a sign-in from the hub's POST.
   *
   * @param string $origin
   *   This site's address.
   * @param mixed $state
   *   The posted state.
   * @param mixed $cookie
   *   The state cookie.
   * @param mixed $token
   *   The posted token.
   *
   * @return array{account: object, return_to: string, sub: string, iat: int}
   *   The account to log in, where to go, the hub user, and when the hub
   *   issued the token.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  public function finish(string $origin, $state, $cookie, $token): array {
    $this->assertAvailable($origin);
    $expired = new SignInRefused('expired', 'The login took too long, or was started in another browser. Try again.');
    if (!is_string($state) || $state === '' || strlen($state) > 128 || !is_string($cookie) || !hash_equals($cookie, $state)) {
      throw $expired;
    }
    $started = db_query('SELECT nonce, origin, return_to, expire FROM {' . self::TABLE . '} WHERE state = :state', [':state' => $state])->fetchAssoc();
    // Each state is used once, whatever happens next; only one request can
    // delete it.
    $deleted = db_delete(self::TABLE)->condition('state', $state)->execute();
    if (!is_array($started) || !$deleted || $started['origin'] !== $origin || (int) $started['expire'] <= $this->time->getCurrentTime()) {
      throw $expired;
    }
    try {
      $claims = $this->verifier->verify(is_string($token) ? $token : '', TokenVerifier::TYPES['sso'], $origin, ['nonce' => (string) $started['nonce']]);
    }
    catch (InvalidToken $e) {
      watchdog('useraccesshub', 'Refused a login from User Access Hub (@reason): @message', [
        '@reason' => $e->reason,
        '@message' => $e->getMessage(),
      ], WATCHDOG_WARNING);
      throw new SignInRefused('invalid', "The login from User Access Hub couldn't be checked. Try again, and if it keeps happening, ask a site administrator to look at the checks on the User Access Hub settings page.");
    }
    // An emergency stop this site wasn't told about: end the old sessions
    // before the new one starts. A token from before a stop is refused.
    if (isset($claims['logout_before'])) {
      $this->logouts->apply($claims['logout_before'], $claims['iat']);
    }
    if ($this->logouts->covers($claims['iat'])) {
      throw new SignInRefused('logged_out', 'Everyone was logged out of this site while you were logging in. Try again.');
    }
    // Changes waiting for this environment, the person's own included,
    // then the person's current state from the token.
    $changes = is_array($claims['changes'] ?? NULL) ? array_slice($claims['changes'], 0, self::MAX_CHANGES) : [];
    foreach ($changes as $change) {
      if (is_array($change)) {
        $this->accounts->applyChange($change);
      }
    }
    $account = $this->accounts->signIn($claims);
    return [
      'account' => $account,
      'return_to' => (string) $started['return_to'],
      'sub' => (string) $claims['sub'],
      'iat' => $claims['iat'],
    ];
  }

  /**
   * A path on this site to return to, else the after-login path.
   *
   * @param mixed $path
   *   The path asked for, from the request.
   */
  public function returnTo($path): string {
    if (is_string($path) && strlen($path) <= 2048 && preg_match(self::PATH_PATTERN, $path)) {
      return $path;
    }
    $default = $this->settings->string('redirect');
    return preg_match(self::PATH_PATTERN, $default) ? $default : '/user';
  }

  /**
   * Removes sign-ins that were never finished: for cron.
   */
  public function purge() {
    db_delete(self::TABLE)->condition('expire', $this->time->getCurrentTime(), '<=')->execute();
  }

  /**
   * Refuses when this address can't use the hub.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  private function assertAvailable(string $origin) {
    $status = $this->connector->status($origin);
    if ($status === 'not_connected') {
      throw new SignInRefused('not_connected', "This site isn't connected to User Access Hub.");
    }
    if ($status === 'unregistered') {
      throw new SignInRefused('unregistered', "This address ($origin) isn't connected to User Access Hub yet. Ask a site administrator to connect this environment.");
    }
  }

}
