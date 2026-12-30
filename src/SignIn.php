<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\Jwt\InvalidToken;
use Drupal\useraccesshub\Jwt\TokenVerifier;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Signing in through the hub (sso-protocol.md §6, security.md A2).
 *
 * Every sign-in starts here: start() keeps a random state and nonce for
 * 10 minutes and binds them to this browser with a state cookie, then
 * sends the browser to the hub. The hub posts the token back with the
 * state; finish() checks the cookie, uses the state once, verifies the
 * token with the nonce, applies the changes it carries and returns the
 * account to log in.
 */
final class SignIn {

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
   * The key value.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface
   */
  private $keyValue;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  private $configFactory;

  /**
   * The time.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  private $time;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $logger;

  /**
   * The emergency stop.
   *
   * @var \Drupal\useraccesshub\Logouts
   */
  private $logouts;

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
  const COLLECTION = 'useraccesshub.sso';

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

  public function __construct(Connection $connection, Connector $connector, TokenVerifier $verifier, Accounts $accounts, KeyValueExpirableFactoryInterface $keyValue, ConfigFactoryInterface $configFactory, TimeInterface $time, LoggerInterface $logger, Logouts $logouts) {
    $this->connection = $connection;
    $this->connector = $connector;
    $this->verifier = $verifier;
    $this->accounts = $accounts;
    $this->keyValue = $keyValue;
    $this->configFactory = $configFactory;
    $this->time = $time;
    $this->logger = $logger;
    $this->logouts = $logouts;
  }

  /**
   * Starts a sign-in: the hub URL and the state cookie.
   *
   * @return array{url: string, cookie: \Symfony\Component\HttpFoundation\Cookie}
   *   Where to send the browser, and the cookie to set.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  public function start(Request $request): array {
    $origin = $request->getSchemeAndHttpHost();
    $this->assertAvailable($origin);
    $state = Base64Url::encode(random_bytes(32));
    $nonce = Base64Url::encode(random_bytes(32));
    $returnTo = $this->returnTo($request->query->get('return_to'));
    $this->keyValue->get(self::COLLECTION)->setWithExpire($state, [
      'nonce' => $nonce,
      'origin' => $origin,
      'return_to' => $returnTo,
    ], self::LIFETIME);

    $query = [
      'site' => $this->connection->siteId(),
      'origin' => $origin,
      'state' => $state,
      'nonce' => $nonce,
      'return_to' => $returnTo,
    ];
    // The constructor, not Cookie::create() (Symfony 4.2, Drupal 9).
    $cookie = new Cookie(self::COOKIE, $state, $this->time->getCurrentTime() + self::LIFETIME, self::SSO_PATH, NULL, TRUE, TRUE, FALSE, Cookie::SAMESITE_NONE);
    return [
      'url' => $this->connection->wwwUrl() . '/sso?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
      'cookie' => $cookie,
    ];
  }

  /**
   * Finishes a sign-in from the hub's POST.
   *
   * @return array{account: \Drupal\user\UserInterface, return_to: string, sub: string, iat: int}
   *   The account to log in, where to go, the hub user, and when the hub
   *   issued the token.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  public function finish(Request $request): array {
    $origin = $request->getSchemeAndHttpHost();
    $this->assertAvailable($origin);
    $state = $request->request->get('state');
    $cookie = $request->cookies->get(self::COOKIE);
    $expired = new SignInRefused('expired', 'The login took too long, or was started in another browser. Try again.');
    if (!is_string($state) || $state === '' || strlen($state) > 128 || !is_string($cookie) || !hash_equals($cookie, $state)) {
      throw $expired;
    }
    $store = $this->keyValue->get(self::COLLECTION);
    $started = $store->get($state);
    // Each state is used once, whatever happens next.
    $store->delete($state);
    if (!is_array($started) || ($started['origin'] ?? NULL) !== $origin) {
      throw $expired;
    }

    $token = $request->request->get('token');
    try {
      $claims = $this->verifier->verify(is_string($token) ? $token : '', TokenVerifier::TYPES['sso'], $origin, ['nonce' => (string) $started['nonce']]);
    }
    catch (InvalidToken $e) {
      $this->logger->warning('Refused a login from User Access Hub (@reason): @message', [
        '@reason' => $e->reason,
        '@message' => $e->getMessage(),
      ]);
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
   * The cookie that removes the state cookie.
   */
  public function clearCookie(): Cookie {
    return new Cookie(self::COOKIE, '', 1, self::SSO_PATH, NULL, TRUE, TRUE, FALSE, Cookie::SAMESITE_NONE);
  }

  /**
   * A path on this site to return to, else the after-login path.
   *
   * @param mixed $path
   *   The path asked for, from the request.
   */
  public function returnTo($path): string {
    if (is_string($path) && strlen($path) <= 2048 && preg_match('#^/(?![/\\\\])[^\s]*$#', $path)) {
      return $path;
    }
    $default = $this->configFactory->get('useraccesshub.settings')->get('redirect');
    return is_string($default) && preg_match('#^/(?![/\\\\])[^\s]*$#', $default) ? $default : '/user';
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
