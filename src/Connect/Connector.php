<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Connect;

use Drupal\useraccesshub\ClockInterface;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\ManagedRoles;
use Drupal\useraccesshub\Origins;
use Drupal\useraccesshub\Settings;

/**
 * The Connect button (sso-protocol.md §2): state, PKCE and the exchange.
 *
 * Starting keeps the state and PKCE verifier for an hour, tied to the admin
 * who clicked, and gives the hub URL to send them to. finish() handles the
 * callback: the state is used once, the code is exchanged with the
 * verifier, and the site ID, issuer and keys URL are stored.
 *
 * A site that already has a site ID but is at an address the hub hasn't
 * registered (a copy of the database) connects the same way, sending its
 * site ID too: Connect this environment.
 */
final class Connector {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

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
   * The origins.
   *
   * @var \Drupal\useraccesshub\Origins
   */
  private $origins;

  /**
   * The managed roles.
   *
   * @var \Drupal\useraccesshub\ManagedRoles
   */
  private $managedRoles;

  /**
   * How long a started connection can be finished, in seconds.
   */
  const LIFETIME = 3600;

  /**
   * Variable: started connections, by state.
   */
  const STARTED = 'connect_started';

  /**
   * Variable: the connection waiting for approval, for the Connection tab.
   */
  const STATE_PENDING = 'connect_pending';

  /**
   * Variable: what the exchange returned (hub page, environment, group).
   */
  const STATE_CONNECTED = 'connected';

  /**
   * The path the hub sends the admin back to.
   */
  const CALLBACK_PATH = 'useraccesshub/connect';

  /**
   * Builds the connector.
   */
  public function __construct(Connection $connection, Settings $settings, ClockInterface $time, Origins $origins, ManagedRoles $managedRoles) {
    $this->connection = $connection;
    $this->settings = $settings;
    $this->time = $time;
    $this->origins = $origins;
    $this->managedRoles = $managedRoles;
  }

  /**
   * This site's state at an address.
   *
   * @param string $origin
   *   The address, as scheme://host[:port].
   *
   * @return string
   *   not_connected, unregistered (connected, but not at this address) or
   *   connected.
   */
  public function status(string $origin): string {
    if (!$this->connection->isConnected()) {
      return 'not_connected';
    }
    return $this->origins->isRegistered($origin) ? 'connected' : 'unregistered';
  }

  /**
   * Starts connecting: the URL of the hub's approval page.
   *
   * @param int $uid
   *   The admin who clicked Connect.
   * @param string $origin
   *   This site's address.
   */
  public function start(int $uid, string $origin): string {
    $state = Base64Url::encode(random_bytes(32));
    $verifier = Base64Url::encode(random_bytes(32));
    $now = $this->time->getCurrentTime();
    $started = $this->started();
    $started[$state] = [
      'verifier' => $verifier,
      'uid' => $uid,
      'origin' => $origin,
      'expires' => $now + self::LIFETIME,
    ];
    $this->settings->set(self::STARTED, $started);
    $query = [
      'origin' => $origin,
      'callback' => url(self::CALLBACK_PATH),
      'state' => $state,
      'code_challenge' => Base64Url::encode(hash('sha256', $verifier, TRUE)),
      'code_challenge_method' => 'S256',
      'name' => drupal_substr((string) variable_get('site_name', 'Drupal'), 0, 200),
    ];
    // Connect this environment: the hub adds this address to the site.
    if ($this->connection->isConnected()) {
      $query['site'] = $this->connection->siteId();
    }
    $url = $this->connection->wwwUrl() . '/connect?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $this->discardPending();
    $this->settings->set(self::STATE_PENDING, [
      'state' => $state,
      'url' => $url,
      'origin' => $origin,
      'started' => $now,
      'expires' => $now + self::LIFETIME,
      'declined' => FALSE,
    ]);
    return $url;
  }

  /**
   * The connection waiting for approval at an address, if any.
   *
   * A declined request is kept, so the Connection tab can say so, until it
   * expires or is started again.
   *
   * @return array{state: string, url: string, origin: string, started: int, expires: int, declined: bool}|null
   *   The request.
   */
  public function pending(string $origin) {
    $pending = $this->settings->get(self::STATE_PENDING);
    if (!is_array($pending) || !isset($pending['state'], $pending['url'], $pending['expires'])
      || ($pending['origin'] ?? NULL) !== $origin
      || $pending['expires'] <= $this->time->getCurrentTime()) {
      return NULL;
    }
    return $pending;
  }

  /**
   * Throws away the request waiting for approval, as Start again does.
   */
  public function discardPending() {
    $pending = $this->settings->get(self::STATE_PENDING);
    if (is_array($pending) && is_string($pending['state'] ?? NULL)) {
      $started = $this->started();
      unset($started[$pending['state']]);
      $this->settings->set(self::STARTED, $started);
    }
    $this->settings->delete([self::STATE_PENDING]);
  }

  /**
   * Finishes connecting from the hub's callback.
   *
   * @param int $uid
   *   The admin the browser belongs to.
   * @param array<string, mixed> $query
   *   The callback's query: state, and code or error.
   *
   * @return array{site: string, hub_url: string, environment: bool}
   *   The site ID, the site's page in the hub, and whether this added an
   *   environment to a site that was already connected.
   *
   * @throws \Drupal\useraccesshub\Connect\ConnectFailed
   */
  public function finish(int $uid, array $query): array {
    $state = $query['state'] ?? NULL;
    $all = $this->started();
    $started = is_string($state) && $state !== '' ? ($all[$state] ?? NULL) : NULL;
    if (!is_array($started) || $started['uid'] !== $uid) {
      throw new ConnectFailed('expired', 'This connection request has expired or was started by someone else. Connect again.');
    }
    // Each state is used once, whatever happens next.
    unset($all[$state]);
    $this->settings->set(self::STARTED, $all);
    if (($query['error'] ?? NULL) === 'access_denied') {
      $pending = $this->settings->get(self::STATE_PENDING);
      if (is_array($pending) && ($pending['state'] ?? NULL) === $state) {
        $this->settings->set(self::STATE_PENDING, ['declined' => TRUE] + $pending);
      }
      throw new ConnectFailed('declined', 'The connection was declined in User Access Hub.');
    }
    $code = $query['code'] ?? NULL;
    if (!is_string($code) || $code === '' || strlen($code) > 128) {
      throw new ConnectFailed('invalid', "User Access Hub didn't send a connect code. Connect again.");
    }
    $result = $this->exchange($code, $started['verifier']);
    $environment = $this->connection->siteId() === $result['site'];
    $this->settings->set('site_id', $result['site']);
    $this->settings->set('issuer', $result['issuer']);
    $this->settings->set('keys_url', $result['keys_url']);
    $this->origins->add($started['origin']);
    // The exchange sent the managed roles: the hub has read them.
    $this->managedRoles->recordRead();
    $this->settings->delete([self::STATE_PENDING]);
    $this->settings->set(self::STATE_CONNECTED, [
      'environment' => $result['environment'],
      'group' => $result['group'],
      'hub_url' => $result['hub_url'],
      'connected' => $this->time->getCurrentTime(),
    ]);
    watchdog('useraccesshub', 'Connected @origin to User Access Hub as @site.', [
      '@origin' => $started['origin'],
      '@site' => $result['site'],
    ], WATCHDOG_NOTICE);
    return ['site' => $result['site'], 'hub_url' => $result['hub_url'], 'environment' => $environment];
  }

  /**
   * This module's version, as the hub records it.
   */
  public function moduleVersion(): string {
    $info = system_get_info('module', 'useraccesshub');
    $version = $info['version'] ?? NULL;
    return is_string($version) && preg_match('/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,31}$/', $version) ? $version : '7.x-2.x-dev';
  }

  /**
   * The started connections that haven't expired, by state.
   *
   * @return array<string, array{verifier: string, uid: int, origin: string, expires: int}>
   *   The connections.
   */
  private function started(): array {
    $started = $this->settings->get(self::STARTED, []);
    $now = $this->time->getCurrentTime();
    return array_filter(is_array($started) ? $started : [], function ($entry) use ($now) {
      return is_array($entry) && is_int($entry['expires'] ?? NULL) && $entry['expires'] > $now;
    });
  }

  /**
   * Exchanges the connect code.
   *
   * @return array{site: string, environment: string, group: string, issuer: string, keys_url: string, hub_url: string}
   *   What the hub answered.
   *
   * @throws \Drupal\useraccesshub\Connect\ConnectFailed
   */
  private function exchange(string $code, string $verifier): array {
    $url = $this->connection->hubUrl() . '/v1/connect/exchange';
    $response = drupal_http_request($url, [
      'method' => 'POST',
      'data' => json_encode([
        'code' => $code,
        'code_verifier' => $verifier,
        'platform' => 'drupal',
        'platform_version' => VERSION,
        'spoke_version' => $this->moduleVersion(),
        'roles' => $this->managedRoles->report(),
      ]),
      'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
      'timeout' => 15,
      'max_redirects' => 0,
    ]);
    $status = (int) $response->code;
    if ($status <= 0) {
      watchdog('useraccesshub', 'The connect exchange with @url failed: @error', [
        '@url' => $url,
        '@error' => $response->error ?? '',
      ], WATCHDOG_ERROR);
      throw new ConnectFailed('unreachable', "This site couldn't reach User Access Hub to finish connecting. Check that it can make HTTPS requests to " . $this->connection->hubUrl() . ', then connect again.');
    }
    $body = json_decode(isset($response->data) ? (string) $response->data : '', TRUE);
    if ($status !== 200) {
      $detail = is_array($body) && is_string($body['detail'] ?? NULL) ? $body['detail'] : "User Access Hub answered $status.";
      watchdog('useraccesshub', 'The connect exchange was refused: @detail', ['@detail' => $detail], WATCHDOG_WARNING);
      throw new ConnectFailed('refused', $detail);
    }
    $fields = ['site', 'environment', 'group', 'issuer', 'keys_url', 'hub_url'];
    $valid = is_array($body)
      && count(array_filter($fields, function ($field) use ($body) {
        return is_string($body[$field] ?? NULL);
      })) === count($fields)
      && preg_match(Connection::SITE_ID_PATTERN, $body['site'])
      && strncmp($body['issuer'], 'http', strlen('http')) === 0
      && strncmp($body['keys_url'], 'http', strlen('http')) === 0;
    if (!$valid) {
      throw new ConnectFailed('refused', "User Access Hub's answer wasn't in the expected format.");
    }
    return $body;
  }

}
