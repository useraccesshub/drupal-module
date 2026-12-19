<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub;

use Drupal\useraccesshub\Jwt\Base64Url;

/**
 * Signs what the hub signs, with a key made for the test.
 *
 * Tests point the module at https://api.hub.test and enable
 * useraccesshub_test, which answers for it (see FakeHttp).
 */
final class FakeHub {

  const HUB = 'https://api.hub.test';
  const WWW = 'https://hub.test';
  const KID = 'fake-hub-1';

  /**
   * The hub's private key.
   *
   * @var resource|\OpenSSLAsymmetricKey
   */
  private $key;

  /**
   * Makes a key.
   */
  public function __construct() {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if ($key === FALSE) {
      throw new \RuntimeException('Could not make a key.');
    }
    $this->key = $key;
  }

  /**
   * The public key set.
   *
   * @return array<int, array<string, string>>
   *   The JWKs.
   */
  public function keys(): array {
    return [self::jwk($this->key, self::KID)];
  }

  /**
   * A JWK for a key.
   *
   * @param resource|\OpenSSLAsymmetricKey $key
   *   The key.
   * @param string $kid
   *   Its ID.
   *
   * @return array<string, string>
   *   The JWK.
   */
  public static function jwk($key, string $kid): array {
    $details = openssl_pkey_get_details($key);
    if (!is_array($details)) {
      throw new \RuntimeException('Could not read the key.');
    }
    return [
      'kty' => 'RSA',
      'alg' => 'RS256',
      'use' => 'sig',
      'kid' => $kid,
      'n' => Base64Url::encode($details['rsa']['n']),
      'e' => Base64Url::encode($details['rsa']['e']),
    ];
  }

  /**
   * Points the site at the fake hub and publishes its key set there.
   */
  public function install() {
    variable_set('useraccesshub_test_hub_url', self::HUB);
    variable_set(FakeHttp::KEYS, $this->keys());
    drupal_static_reset('useraccesshub_service');
  }

  /**
   * Has the fake hub accept a connect code, and answer with this site.
   *
   * @param string $code
   *   The connect code.
   * @param string $challenge
   *   The code challenge the site sent with it.
   * @param string $site
   *   The site ID to answer.
   */
  public function expectExchange(string $code, string $challenge, string $site) {
    variable_set(FakeHttp::EXCHANGE, [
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
   * @param array<string, mixed> $header
   *   Header values to change; NULL leaves one out.
   * @param resource|\OpenSSLAsymmetricKey|null $key
   *   The signing key; the hub's by default.
   */
  public function sign(string $type, array $claims, array $header = [], $key = NULL): string {
    $now = time();
    $claims += ['iat' => $now, 'exp' => $now + 60, 'jti' => bin2hex(random_bytes(12))];
    $header = array_filter($header + ['alg' => 'RS256', 'typ' => $type, 'kid' => self::KID], function ($value) {
      return $value !== NULL;
    });
    $claims = array_filter($claims, function ($value) {
      return $value !== NULL;
    });
    $input = Base64Url::encode((string) json_encode($header)) . '.' . Base64Url::encode((string) json_encode($claims));
    openssl_sign($input, $signature, $key ?? $this->key, OPENSSL_ALGO_SHA256);
    return $input . '.' . Base64Url::encode($signature);
  }

  /**
   * The hub's private key.
   *
   * @return resource|\OpenSSLAsymmetricKey
   *   The key.
   */
  public function privateKey() {
    return $this->key;
  }

}
