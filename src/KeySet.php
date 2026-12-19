<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;


/**
 * The hub's public keys (sso-protocol.md §4, security.md A4).
 *
 * - The key set is cached for 5 minutes. After that it's refetched with
 *   If-None-Match, and a 304 keeps the cached keys for another 5 minutes.
 * - A kid that isn't in the set refetches at most once a minute.
 * - A failed fetch keeps the last good keys and is retried at most once a
 *   minute, so a keys outage doesn't stop logins and the site doesn't
 *   flood the hub.
 * - Each fetch records the server's Date header, for the clock check.
 */
final class KeySet {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The settings, for the last retry.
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
   * How long a fetched key set is used before it's checked again.
   */
  const MAX_AGE = 300;

  /**
   * Least time between refetches for an unknown kid, or after a failure.
   */
  const REFETCH_INTERVAL = 60;

  /**
   * The largest key set accepted, in bytes.
   */
  const MAX_BYTES = 65536;

  /**
   * The cache ID.
   */
  const CID = 'useraccesshub:keyset';

  /**
   * The variable for the last forced or failed fetch.
   */
  const STATE_RETRY = 'keyset_retry';

  /**
   * The cache bin.
   */
  const BIN = 'cache';

  /**
   * Builds the key set.
   */
  public function __construct(Connection $connection, Settings $settings, ClockInterface $time) {
    $this->connection = $connection;
    $this->settings = $settings;
    $this->time = $time;
  }

  /**
   * A public key by its kid, as a JWK, or NULL if the hub has no such key.
   *
   * @return array{kty: string, kid: string, alg: string, n: string, e: string}|null
   *   The key.
   *
   * @phpstan-impure
   */
  public function key(string $kid) {
    $set = $this->current();
    if (isset($set['keys'][$kid])) {
      return $set['keys'][$kid];
    }
    // Just fetched: asking again won't find it.
    if ($set['fetched'] === $this->time->getCurrentTime() || !$this->mayRetry()) {
      return NULL;
    }
    $set = $this->fetch($set);
    return $set['keys'][$kid] ?? NULL;
  }

  /**
   * What the last fetch found, for the checks on the Connection tab.
   *
   * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, count: int}|null
   *   The URL, when keys were last fetched (0 if never), the hub's Date
   *   then, the ETag, the last error and how many keys are held; NULL if
   *   no fetch was tried for this URL.
   */
  public function lastFetch() {
    $set = $this->stored();
    if ($set === NULL) {
      return NULL;
    }
    $set['count'] = count($set['keys']);
    unset($set['keys']);
    return $set;
  }

  /**
   * Fetches the key set now, whatever the cache says.
   *
   * @return bool
   *   Whether the hub answered with a key set (or 304 for the one held).
   *
   * @phpstan-impure
   */
  public function refresh(): bool {
    $set = $this->fetch($this->stored());
    return $set['error'] === NULL;
  }

  /**
   * The key set: cached if fresh, else fetched.
   *
   * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}
   *   The set.
   */
  private function current(): array {
    $set = $this->stored();
    $now = $this->time->getCurrentTime();
    if ($set !== NULL && $set['error'] === NULL && $now - $set['fetched'] < self::MAX_AGE) {
      return $set;
    }
    if ($set !== NULL && $set['error'] !== NULL && !$this->mayRetry()) {
      return $set;
    }
    return $this->fetch($set);
  }

  /**
   * The stored set, if it's for the current keys URL.
   *
   * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}|null
   *   The set.
   */
  private function stored() {
    $cached = cache_get(self::CID, self::BIN);
    $set = $cached ? $cached->data : NULL;
    if (!is_array($set) || ($set['url'] ?? NULL) !== $this->connection->keysUrl()) {
      return NULL;
    }
    return $set;
  }

  /**
   * Whether a forced fetch may happen now; if so, notes that it did.
   */
  private function mayRetry(): bool {
    $now = $this->time->getCurrentTime();
    $last = $this->settings->get(self::STATE_RETRY);
    if (is_int($last) && $now - $last < self::REFETCH_INTERVAL) {
      return FALSE;
    }
    $this->settings->set(self::STATE_RETRY, $now);
    return TRUE;
  }

  /**
   * Fetches the key set, conditionally if one is held.
   *
   * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}|null $held
   *   The set held now, if any.
   *
   * @return array{url: string, fetched: int, date: int|null, etag: string, error: string|null, keys: array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>}
   *   The new set; on failure, the held keys (or none) with the error.
   */
  private function fetch($held): array {
    $url = $this->connection->keysUrl();
    $now = $this->time->getCurrentTime();
    $set = $held ?? ['url' => $url, 'fetched' => 0, 'date' => NULL, 'etag' => '', 'error' => NULL, 'keys' => []];
    $headers = ['Accept' => 'application/json'];
    if ($held !== NULL && $held['etag'] !== '' && $held['keys'] !== []) {
      $headers['If-None-Match'] = $held['etag'];
    }

    try {
      if (!$this->allowedUrl($url)) {
        throw new \UnexpectedValueException('The keys URL must use HTTPS.');
      }
      $response = drupal_http_request($url, [
        'headers' => $headers,
        'timeout' => 5,
        'max_redirects' => 0,
      ]);
      $status = (int) $response->code;
      $date = isset($response->headers['date']) ? (strtotime($response->headers['date']) ?: NULL) : NULL;
      if ($status === 304 && isset($headers['If-None-Match'])) {
        $set = ['fetched' => $now, 'date' => $date, 'error' => NULL] + $set;
      }
      elseif ($status === 200) {
        $body = isset($response->data) ? (string) $response->data : '';
        if (strlen($body) > self::MAX_BYTES) {
          throw new \UnexpectedValueException('The key set is too large.');
        }
        $set = [
          'url' => $url,
          'fetched' => $now,
          'date' => $date,
          'etag' => isset($response->headers['etag']) ? (string) $response->headers['etag'] : '',
          'error' => NULL,
          'keys' => self::parse($body),
        ];
      }
      elseif ($status <= 0) {
        // drupal_http_request() gives a negative code when it can't connect.
        throw new \UnexpectedValueException(isset($response->error) ? (string) $response->error : 'No answer.');
      }
      else {
        throw new \UnexpectedValueException("The hub answered $status.");
      }
    }
    catch (\UnexpectedValueException $e) {
      watchdog('useraccesshub', "Could not fetch the hub's keys from @url: @error", [
        '@url' => $url,
        '@error' => $e->getMessage(),
      ], WATCHDOG_WARNING);
      $this->settings->set(self::STATE_RETRY, $now);
      $set = ['error' => $e->getMessage()] + $set;
    }
    cache_set(self::CID, $set, self::BIN);
    return $set;
  }

  /**
   * The RS256 signing keys in a JWK set, by kid.
   *
   * @return array<string, array{kty: string, kid: string, alg: string, n: string, e: string}>
   *   The keys.
   *
   * @throws \UnexpectedValueException
   */
  public static function parse(string $json): array {
    // json_last_error(): JSON_THROW_ON_ERROR is PHP 7.3.
    $data = json_decode($json, TRUE, 8);
    if (json_last_error() !== JSON_ERROR_NONE) {
      throw new \UnexpectedValueException('The response isn\'t JSON: ' . json_last_error_msg());
    }
    if (!is_array($data) || !isset($data['keys']) || !is_array($data['keys'])) {
      throw new \UnexpectedValueException('The response isn\'t a key set.');
    }
    $keys = [];
    foreach ($data['keys'] as $key) {
      if (!is_array($key) || ($key['kty'] ?? NULL) !== 'RSA') {
        continue;
      }
      if (($key['use'] ?? 'sig') !== 'sig' || ($key['alg'] ?? 'RS256') !== 'RS256') {
        continue;
      }
      if (!is_string($key['kid'] ?? NULL) || !is_string($key['n'] ?? NULL) || !is_string($key['e'] ?? NULL) || $key['kid'] === '') {
        continue;
      }
      $keys[$key['kid']] = [
        'kty' => 'RSA',
        'kid' => $key['kid'],
        'alg' => 'RS256',
        'n' => $key['n'],
        'e' => $key['e'],
      ];
    }
    return $keys;
  }

  /**
   * HTTPS, or plain HTTP for a non-production hub on a developer machine.
   */
  private function allowedUrl(string $url): bool {
    return strncmp($url, 'https://', strlen('https://')) === 0 || (!$this->connection->isProductionHub() && strncmp($url, 'http://', strlen('http://')) === 0);
  }

}
