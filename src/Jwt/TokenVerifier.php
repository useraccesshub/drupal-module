<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Jwt;

use Drupal\useraccesshub\ClockInterface;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\KeySet;
use Drupal\useraccesshub\Origins;

/**
 * Verifies JWTs the hub signed (sso-protocol.md §4-5, security.md B).
 *
 * Cheap checks come first, so a bad token never costs a key fetch:
 * well-formed, RS256 only, the expected typ, a connected site, site, iss,
 * aud, then the time and jti. Only then is the key looked up and the
 * signature checked with openssl_verify (no JWT library). A jti is
 * recorded only after the signature is good, so forged tokens can't fill
 * the replay store, and it's recorded atomically (the table's primary key),
 * so two web servers can't both accept the same token. The hub sends tokens
 * only to registered environments, so a verified token's aud is recorded as
 * one.
 */
final class TokenVerifier {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The key set.
   *
   * @var \Drupal\useraccesshub\KeySet
   */
  private $keySet;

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
   * Clock leeway, in seconds.
   */
  const LEEWAY = 30;

  /**
   * The longest a hub token may live, in seconds.
   */
  const MAX_LIFETIME = 300;

  /**
   * Each kind of message's typ.
   */
  const TYPES = [
    'sso' => 'uah-sso+jwt',
    'notify' => 'uah-notify+jwt',
    'verify' => 'uah-verify+jwt',
    'roles' => 'uah-roles+jwt',
    'packages' => 'uah-packages+jwt',
    'logout' => 'uah-logout+jwt',
  ];

  /**
   * The table of seen jtis.
   */
  const JTI_TABLE = 'useraccesshub_jti';

  /**
   * Builds the verifier.
   */
  public function __construct(Connection $connection, KeySet $keySet, ClockInterface $time, Origins $origins) {
    $this->connection = $connection;
    $this->keySet = $keySet;
    $this->time = $time;
    $this->origins = $origins;
  }

  /**
   * Verifies a token and returns its claims.
   *
   * @param string $jwt
   *   The token.
   * @param string $type
   *   The typ it must have: one of self::TYPES.
   * @param string $audience
   *   This site's origin, which must be the token's aud.
   * @param array<string, string> $expect
   *   More claims that must match exactly, such as the SSO nonce.
   *
   * @return array<string, mixed>
   *   The claims.
   *
   * @throws \Drupal\useraccesshub\Jwt\InvalidToken
   */
  public function verify(string $jwt, string $type, string $audience, array $expect = []): array {
    list($header, $claims, $input, $signature) = self::decode($jwt);

    // Exactly RS256: never none, never HMAC with the public key.
    if (($header['alg'] ?? NULL) !== 'RS256') {
      throw new InvalidToken('wrong_algorithm', 'Only RS256 is accepted.');
    }
    if (($header['typ'] ?? NULL) !== $type) {
      throw new InvalidToken('wrong_type', "Expected a $type token.");
    }
    if (!is_string($header['kid'] ?? NULL) || $header['kid'] === '') {
      throw new InvalidToken('malformed', 'The token has no kid.');
    }
    $siteId = $this->connection->siteId();
    if ($siteId === NULL) {
      throw new InvalidToken('not_connected', 'This site isn\'t connected.');
    }
    if (($claims['site'] ?? NULL) !== $siteId) {
      throw new InvalidToken('wrong_site', 'The token is for another site.');
    }
    if (($claims['iss'] ?? NULL) !== $this->connection->issuer()) {
      throw new InvalidToken('wrong_issuer', 'The token is from another issuer.');
    }
    if (($claims['aud'] ?? NULL) !== $audience) {
      throw new InvalidToken('wrong_audience', "The token is for another address than $audience.");
    }
    $now = $this->time->getCurrentTime();
    $issued = $claims['iat'] ?? NULL;
    $expires = $claims['exp'] ?? NULL;
    if (!is_int($issued) || !is_int($expires) || $expires <= $issued) {
      throw new InvalidToken('malformed', 'The token\'s iat or exp is missing or wrong.');
    }
    if ($expires + self::LEEWAY < $now) {
      throw new InvalidToken('expired', 'The token has expired.');
    }
    if ($issued - self::LEEWAY > $now || $expires - $issued > self::MAX_LIFETIME) {
      throw new InvalidToken('not_yet_valid', 'The token was issued in the future or lives too long.');
    }
    $jti = $claims['jti'] ?? NULL;
    if (!is_string($jti) || $jti === '' || strlen($jti) > 128) {
      throw new InvalidToken('malformed', 'The token has no jti.');
    }
    foreach ($expect as $claim => $value) {
      if (!isset($claims[$claim]) || !is_string($claims[$claim]) || !hash_equals($value, $claims[$claim])) {
        throw new InvalidToken('claim_mismatch', "The token's $claim doesn't match.");
      }
    }

    $key = $this->keySet->key($header['kid']);
    if ($key === NULL) {
      throw new InvalidToken('unknown_key', 'The hub has no key ' . $header['kid'] . '.');
    }
    if (openssl_verify($input, $signature, Rsa::pemFromJwk($key['n'], $key['e']), OPENSSL_ALGO_SHA256) !== 1) {
      throw new InvalidToken('bad_signature', 'The signature doesn\'t match the hub\'s key.');
    }

    // Kept until the token can no longer be accepted.
    try {
      db_insert(self::JTI_TABLE)
        ->fields(['jti' => $jti, 'expire' => $expires + self::LEEWAY])
        ->execute();
    }
    catch (\PDOException $e) {
      throw new InvalidToken('replayed', 'The token was already used.');
    }
    $this->origins->add($audience);
    return $claims;
  }

  /**
   * Verifies a signed hub → site request and returns the claims.
   *
   * The JWT is in Authorization: Bearer, and its htm, htu and bh must match
   * the request's method, target and body.
   *
   * @param array{method: string, uri: string, origin: string, body: string, authorization: string} $request
   *   The request: see self::currentRequest().
   * @param string $type
   *   The typ for this endpoint.
   *
   * @return array<string, mixed>
   *   The claims.
   *
   * @throws \Drupal\useraccesshub\Jwt\InvalidToken
   */
  public function verifyRequest(array $request, string $type): array {
    if (!preg_match('/^Bearer\s+(\S+)$/', $request['authorization'], $matches)) {
      throw new InvalidToken('malformed', 'No bearer token.');
    }
    $claims = $this->verify($matches[1], $type, $request['origin']);
    $bodyHash = Base64Url::encode(hash('sha256', $request['body'], TRUE));
    if (($claims['htm'] ?? NULL) !== $request['method']
      || ($claims['htu'] ?? NULL) !== $request['uri']
      || !is_string($claims['bh'] ?? NULL)
      || !hash_equals($bodyHash, $claims['bh'])) {
      throw new InvalidToken('wrong_request', 'The token is for a different request.');
    }
    return $claims;
  }

  /**
   * The current request's parts, for verifyRequest().
   *
   * @return array{method: string, uri: string, origin: string, body: string, authorization: string}
   *   The method, the path and query, this site's origin, the body and the
   *   Authorization header.
   */
  public static function currentRequest(): array {
    // Some PHP setups only pass Authorization on after a rewrite.
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return [
      'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
      'uri' => request_uri(),
      'origin' => strtolower((string) $GLOBALS['base_root']),
      'body' => (string) file_get_contents('php://input'),
      'authorization' => (string) $authorization,
    ];
  }

  /**
   * Deletes the jtis that can no longer be replayed.
   */
  public function purge() {
    db_delete(self::JTI_TABLE)
      ->condition('expire', $this->time->getCurrentTime(), '<')
      ->execute();
  }

  /**
   * Splits and decodes a JWT.
   *
   * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: string, 3: string}
   *   The header, the claims, the signed input and the raw signature.
   *
   * @throws \Drupal\useraccesshub\Jwt\InvalidToken
   */
  public static function decode(string $jwt): array {
    if (strlen($jwt) > 16384) {
      throw new InvalidToken('malformed', 'The token is too long.');
    }
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
      throw new InvalidToken('malformed', 'A JWT has three parts.');
    }
    $header = $claims = NULL;
    $signature = '';
    try {
      // json_last_error() after each: JSON_THROW_ON_ERROR is PHP 7.3.
      $header = json_decode(Base64Url::decode($parts[0]), TRUE, 8);
      $valid = json_last_error() === JSON_ERROR_NONE;
      $claims = json_decode(Base64Url::decode($parts[1]), TRUE, 16);
      $valid = $valid && json_last_error() === JSON_ERROR_NONE;
      $signature = Base64Url::decode($parts[2]);
    }
    catch (\InvalidArgumentException $exception) {
      $valid = FALSE;
    }
    if (!$valid) {
      throw new InvalidToken('malformed', 'The token isn\'t valid base64url JSON.');
    }
    if (!is_array($header) || !is_array($claims) || $signature === '') {
      throw new InvalidToken('malformed', 'The token isn\'t a JWT.');
    }
    return [$header, $claims, $parts[0] . '.' . $parts[1], $signature];
  }

}
