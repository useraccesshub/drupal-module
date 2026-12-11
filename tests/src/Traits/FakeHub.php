<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Traits;

use Drupal\Core\State\StateInterface;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub_test\FakeHubMiddleware;

/**
 * Signs what the hub signs, with a key made for the test.
 *
 * Functional tests point the module at https://api.hub.test (settings.php
 * constants) and enable useraccesshub_test, which answers for it from
 * what install() and expectExchange() put in state.
 */
final class FakeHub {

  public const HUB = 'https://api.hub.test';
  public const WWW = 'https://hub.test';
  public const KID = 'fake-hub-1';

  /**
   * The hub's private key.
   */
  private \OpenSSLAsymmetricKey $key;

  public function __construct() {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$key instanceof \OpenSSLAsymmetricKey) {
      throw new \RuntimeException('Could not make a key.');
    }
    $this->key = $key;
  }

  /**
   * The public key set.
   *
   * @return list<array<string, string>>
   *   The JWKs.
   */
  public function keys(): array {
    $details = openssl_pkey_get_details($this->key);
    if (!is_array($details)) {
      throw new \RuntimeException('Could not read the key.');
    }
    $key = [
      'kty' => 'RSA',
      'alg' => 'RS256',
      'use' => 'sig',
      'kid' => self::KID,
      'n' => Base64Url::encode($details['rsa']['n']),
      'e' => Base64Url::encode($details['rsa']['e']),
    ];
    return [$key];
  }

  /**
   * Publishes the key set at the fake hub.
   */
  public function install(StateInterface $state): void {
    $state->set(FakeHubMiddleware::STATE_KEYS, $this->keys());
  }

  /**
   * Has the fake hub accept a connect code, and answer with this site.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The site's state.
   * @param string $code
   *   The connect code.
   * @param string $challenge
   *   The code challenge the site sent with it.
   * @param string $site
   *   The site ID to answer.
   */
  public function expectExchange(StateInterface $state, string $code, string $challenge, string $site): void {
    $state->set(FakeHubMiddleware::STATE_EXCHANGE, [
      'code' => $code,
      'challenge' => $challenge,
      'answer' => [
        'site' => $site,
        'environment' => 'uahe_01jzzzzzzzzzzzzzzzzzzzzzzz',
        'group' => 'uahg_01jzzzzzzzzzzzzzzzzzzzzzzz',
        'issuer' => self::HUB,
        'keys_url' => self::HUB . '/v1/hub/keys',
        'hub_url' => self::WWW . '/sites/' . $site,
      ],
    ]);
  }

  /**
   * The connect exchange requests the fake hub received.
   *
   * @return list<array<string, mixed>>
   *   Their bodies.
   */
  public static function exchanges(StateInterface $state): array {
    return $state->get(FakeHubMiddleware::STATE_REQUESTS, []);
  }

  /**
   * An SSO token.
   *
   * @param string $origin
   *   The site's address (aud).
   * @param string $site
   *   The site ID.
   * @param string $nonce
   *   The nonce the site sent.
   * @param array<string, mixed> $claims
   *   The person, and any claim to change.
   */
  public function sso(string $origin, string $site, string $nonce, array $claims): string {
    return $this->sign('uah-sso+jwt', $claims + [
      'iss' => self::HUB,
      'aud' => $origin,
      'site' => $site,
      'nonce' => $nonce,
      'email_verified' => TRUE,
      'roles' => [],
      'version' => 1,
      'changes' => [],
    ]);
  }

  /**
   * The Authorization header of a signed hub-to-site request.
   *
   * @param string $message
   *   The message: verify, roles, notify or packages.
   * @param string $origin
   *   The site's address (aud).
   * @param string $site
   *   The site ID.
   * @param string $path
   *   The path requested.
   * @param string $body
   *   The JSON body.
   */
  public function authorization(string $message, string $origin, string $site, string $path, string $body): string {
    return 'Bearer ' . $this->sign("uah-$message+jwt", [
      'iss' => self::HUB,
      'aud' => $origin,
      'site' => $site,
      'htm' => 'POST',
      'htu' => $path,
      'bh' => Base64Url::encode(hash('sha256', $body, TRUE)),
    ]);
  }

  /**
   * A JWT, signed now, for 60 seconds.
   *
   * @param string $type
   *   The typ.
   * @param array<string, mixed> $claims
   *   The claims; iat, exp and jti are added.
   */
  public function sign(string $type, array $claims): string {
    $now = time();
    $claims += ['iat' => $now, 'exp' => $now + 60, 'jti' => bin2hex(random_bytes(12))];
    $header = ['alg' => 'RS256', 'typ' => $type, 'kid' => self::KID];
    $input = Base64Url::encode((string) json_encode($header)) . '.' . Base64Url::encode((string) json_encode($claims));
    openssl_sign($input, $signature, $this->key, OPENSSL_ALGO_SHA256);
    return $input . '.' . Base64Url::encode($signature);
  }

}
