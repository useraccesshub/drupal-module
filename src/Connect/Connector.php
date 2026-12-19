<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Connect;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\ManagedRoles;
use Drupal\useraccesshub\Origins;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Connect button (sso-protocol.md §2): state, PKCE and the exchange.
 *
 * Starting keeps the state and PKCE verifier for an hour, tied to the admin
 * who clicked, and gives the hub URL to send them to. finish() handles the
 * callback: the state is used once, the code is exchanged with the
 * verifier, and the site ID, issuer and keys URL are stored.
 *
 * A site that already has a site ID but is at an address the hub hasn't
 * registered (a copy of the database or config) connects the same way,
 * sending its site ID too: Connect this environment.
 */
final class Connector {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  private $configFactory;

  /**
   * The key value.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface
   */
  private $keyValue;

  /**
   * The state.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  private $state;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  private $httpClient;

  /**
   * The module list.
   *
   * @var \Drupal\Core\Extension\ModuleExtensionList
   */
  private $moduleList;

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
  public const LIFETIME = 3600;

  /**
   * Started connections, by state.
   */
  public const COLLECTION = 'useraccesshub.connect';

  /**
   * State key: the connection waiting for approval, for the Connection tab.
   */
  public const STATE_PENDING = 'useraccesshub.connect_pending';

  /**
   * State key: what the exchange returned (hub page, environment, group).
   */
  public const STATE_CONNECTED = 'useraccesshub.connected';

  public function __construct(Connection $connection, ConfigFactoryInterface $configFactory, KeyValueExpirableFactoryInterface $keyValue, StateInterface $state, ClientInterface $httpClient, ModuleExtensionList $moduleList, TimeInterface $time, LoggerInterface $logger, Origins $origins, ManagedRoles $managedRoles) {
    $this->connection = $connection;
    $this->configFactory = $configFactory;
    $this->keyValue = $keyValue;
    $this->state = $state;
    $this->httpClient = $httpClient;
    $this->moduleList = $moduleList;
    $this->time = $time;
    $this->logger = $logger;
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
   *
   * @phpstan-impure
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
   * @param \Drupal\Core\Session\AccountInterface $user
   *   The admin who clicked Connect.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, for this site's origin.
   */
  public function start(AccountInterface $user, Request $request): string {
    $state = Base64Url::encode(random_bytes(32));
    $verifier = Base64Url::encode(random_bytes(32));
    $now = $this->time->getCurrentTime();
    $origin = $request->getSchemeAndHttpHost();
    $this->keyValue->get(self::COLLECTION)->setWithExpire($state, [
      'verifier' => $verifier,
      'uid' => (int) $user->id(),
      'origin' => $origin,
      'started' => $now,
    ], self::LIFETIME);

    $query = [
      'origin' => $origin,
      'callback' => Url::fromRoute('useraccesshub.connect_callback')->toString(),
      'state' => $state,
      'code_challenge' => Base64Url::encode(hash('sha256', $verifier, TRUE)),
      'code_challenge_method' => 'S256',
      'name' => mb_substr((string) $this->configFactory->get('system.site')->get('name'), 0, 200),
    ];
    // Connect this environment: the hub adds this address to the site.
    if ($this->connection->isConnected()) {
      $query['site'] = $this->connection->siteId();
    }
    $url = $this->connection->wwwUrl() . '/connect?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $this->discardPending();
    $this->state->set(self::STATE_PENDING, [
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
   *
   * @phpstan-impure
   */
  public function pending(string $origin): ?array {
    $pending = $this->state->get(self::STATE_PENDING);
    if (!is_array($pending) || !isset($pending['state'], $pending['url'], $pending['expires'])
      || ($pending['origin'] ?? NULL) !== $origin
      || $pending['expires'] <= $this->time->getCurrentTime()) {
      return NULL;
    }
    /** @var array{state: string, url: string, origin: string, started: int, expires: int, declined: bool} $pending */
    return $pending;
  }

  /**
   * Throws away the request waiting for approval, as Start again does.
   */
  public function discardPending(): void {
    $pending = $this->state->get(self::STATE_PENDING);
    if (is_array($pending) && is_string($pending['state'] ?? NULL)) {
      $this->keyValue->get(self::COLLECTION)->delete($pending['state']);
    }
    $this->state->delete(self::STATE_PENDING);
  }

  /**
   * Finishes connecting from the hub's callback.
   *
   * @param \Drupal\Core\Session\AccountInterface $user
   *   The admin the browser belongs to.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The callback request: state, and code or error.
   *
   * @return array{site: string, hub_url: string, environment: bool}
   *   The site ID, the site's page in the hub, and whether this added an
   *   environment to a site that was already connected.
   *
   * @throws \Drupal\useraccesshub\Connect\ConnectFailed
   */
  public function finish(AccountInterface $user, Request $request): array {
    $state = $request->query->get('state');
    $store = $this->keyValue->get(self::COLLECTION);
    $started = is_string($state) && $state !== '' ? $store->get($state) : NULL;
    if (!is_array($started) || $started['uid'] !== (int) $user->id()) {
      throw new ConnectFailed('expired', 'This connection request has expired or was started by someone else. Connect again.');
    }
    // Each state is used once, whatever happens next.
    $store->delete($state);

    if ($request->query->get('error') === 'access_denied') {
      $pending = $this->state->get(self::STATE_PENDING);
      if (is_array($pending) && ($pending['state'] ?? NULL) === $state) {
        $this->state->set(self::STATE_PENDING, ['declined' => TRUE] + $pending);
      }
      throw new ConnectFailed('declined', 'The connection was declined in User Access Hub.');
    }
    $code = $request->query->get('code');
    if (!is_string($code) || $code === '' || strlen($code) > 128) {
      throw new ConnectFailed('invalid', 'User Access Hub didn\'t send a connect code. Connect again.');
    }

    $result = $this->exchange($code, $started['verifier']);
    $environment = $this->connection->siteId() === $result['site'];
    $this->configFactory->getEditable('useraccesshub.settings')
      ->set('site_id', $result['site'])
      ->set('issuer', $result['issuer'])
      ->set('keys_url', $result['keys_url'])
      ->save();
    $this->origins->add($started['origin']);
    // The exchange sent the managed roles: the hub has read them.
    $this->managedRoles->recordRead();
    $this->state->delete(self::STATE_PENDING);
    $this->state->set(self::STATE_CONNECTED, [
      'environment' => $result['environment'],
      'group' => $result['group'],
      'hub_url' => $result['hub_url'],
      'connected' => $this->time->getCurrentTime(),
    ]);
    $this->logger->notice('Connected @origin to User Access Hub as @site.', [
      '@origin' => $started['origin'],
      '@site' => $result['site'],
    ]);
    return ['site' => $result['site'], 'hub_url' => $result['hub_url'], 'environment' => $environment];
  }

  /**
   * This module's version, as the hub records it.
   */
  public function moduleVersion(): string {
    $version = $this->moduleList->getExtensionInfo('useraccesshub')['version'] ?? NULL;
    return is_string($version) && preg_match('/^[0-9A-Za-z][0-9A-Za-z.+_-]{0,31}$/', $version) ? $version : '3.3.x-dev';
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
    try {
      $response = $this->httpClient->request('POST', $url, [
        'json' => [
          'code' => $code,
          'code_verifier' => $verifier,
          'platform' => 'drupal',
          'platform_version' => \Drupal::VERSION,
          'spoke_version' => $this->moduleVersion(),
          'roles' => $this->managedRoles->report(),
        ],
        'headers' => ['Accept' => 'application/json'],
        'timeout' => 15,
        'connect_timeout' => 5,
        'allow_redirects' => FALSE,
        'http_errors' => FALSE,
      ]);
    }
    catch (GuzzleException $e) {
      $this->logger->error('The connect exchange with @url failed: @error', [
        '@url' => $url,
        '@error' => $e->getMessage(),
      ]);
      throw new ConnectFailed('unreachable', 'This site couldn\'t reach User Access Hub to finish connecting. Check that it can make HTTPS requests to ' . $this->connection->hubUrl() . ', then connect again.');
    }
    $body = json_decode((string) $response->getBody(), TRUE);
    if ($response->getStatusCode() !== 200) {
      $detail = is_array($body) && is_string($body['detail'] ?? NULL) ? $body['detail'] : 'User Access Hub answered ' . $response->getStatusCode() . '.';
      $this->logger->warning('The connect exchange was refused: @detail', ['@detail' => $detail]);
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
      throw new ConnectFailed('refused', 'User Access Hub\'s answer wasn\'t in the expected format.');
    }
    /** @var array{site: string, environment: string, group: string, issuer: string, keys_url: string, hub_url: string} $body */
    return $body;
  }

}
