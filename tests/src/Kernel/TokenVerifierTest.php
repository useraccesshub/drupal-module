<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\Jwt\InvalidToken;
use Drupal\useraccesshub\Jwt\TokenVerifier;
use Drupal\useraccesshub\KeySet;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * Every way a hub token can be refused, and the one way it's accepted.
 *
 * @group useraccesshub
 */
#[CoversClass(TokenVerifier::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class TokenVerifierTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  private const SITE = 'uahs_01HZZZZZZZZZZZZZZZZZZZZZZZ';
  private const ORIGIN = 'https://shop.example.com';
  private const ISSUER = 'https://api.useraccesshub.com';

  /**
   * The hub's private key.
   */
  private \OpenSSLAsymmetricKey $private;

  /**
   * The hub's public key as a JWK.
   *
   * @var array<string, string>
   */
  private array $jwk;

  /**
   * The clock.
   */
  private FakeTime $clock;

  /**
   * Requests to the fake key set.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: mixed, options: array<mixed>}>
   */
  private array $sent = [];

  /**
   * The verifier under test.
   */
  private TokenVerifier $verifier;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['useraccesshub']);
    $this->config('useraccesshub.settings')->set('site_id', self::SITE)->save();
    $this->clock = new FakeTime();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
    $this->private = $key;
    $this->jwk = $this->jwkFor($key, 'k1');
    $this->verifier = $this->verifierWith([$this->jwk]);
  }

  /**
   * A good token is accepted once; the same token again is a replay.
   */
  public function testAcceptedOnceThenReplayed(): void {
    $token = $this->token();
    $claims = $this->verifier->verify($token, 'uah-sso+jwt', self::ORIGIN, ['nonce' => 'n-123']);
    $this->assertSame('uahu_person', $claims['sub']);
    $this->assertTrue($this->container->get('useraccesshub.origins')->isRegistered(self::ORIGIN), 'A verified token registers its aud.');
    $this->assertRefused('replayed', $token);
  }

  /**
   * Leeway: 30 seconds either side, no more.
   */
  public function testLeeway(): void {
    $this->clock->now += 60 + TokenVerifier::LEEWAY;
    $this->verifier->verify($this->token(['iat' => 1_800_000_000, 'exp' => 1_800_000_060]), 'uah-sso+jwt', self::ORIGIN);
    $this->clock->now += 1;
    $this->assertRefused('expired', $this->token(['iat' => 1_800_000_000, 'exp' => 1_800_000_060]));
    $future = $this->clock->now + TokenVerifier::LEEWAY + 1;
    $this->assertRefused('not_yet_valid', $this->token(['iat' => $future, 'exp' => $future + 60]));
    $this->assertRefused('not_yet_valid', $this->token(['exp' => $this->clock->now + 600]));
  }

  /**
   * Each claim is checked exactly.
   */
  public function testClaims(): void {
    $this->assertRefused('wrong_site', $this->token(['site' => 'uahs_01HYYYYYYYYYYYYYYYYYYYYYYY']));
    $this->assertRefused('wrong_issuer', $this->token(['iss' => 'https://evil.example.com']));
    $this->assertRefused('wrong_audience', $this->token(['aud' => 'https://other.example.com']));
    $this->assertRefused('claim_mismatch', $this->token(['nonce' => 'n-999']), ['nonce' => 'n-123']);
    $this->assertRefused('claim_mismatch', $this->token(['nonce' => NULL]), ['nonce' => 'n-123']);
    $this->assertRefused('malformed', $this->token(['jti' => NULL]));
    $this->assertRefused('malformed', $this->token(['exp' => NULL]));
    $this->assertRefused('malformed', $this->token(['exp' => '1800000060']));
    $this->assertCount(0, $this->sent, 'No claim failure fetches the keys.');
    $this->assertSame([], $this->container->get('useraccesshub.origins')->all(), 'Refused tokens register nothing.');
  }

  /**
   * Each endpoint takes one typ, and only RS256.
   */
  public function testTypeAndAlgorithm(): void {
    $this->assertRefused('wrong_type', $this->token([], ['typ' => 'uah-notify+jwt']));
    $this->assertRefused('wrong_type', $this->token([], ['typ' => NULL]));
    $this->assertRefused('wrong_algorithm', $this->token([], ['alg' => 'none']));
    $this->assertRefused('wrong_algorithm', $this->token([], ['alg' => 'RS512']));

    // Algorithm confusion: HS256 "signed" with the public key as the secret.
    $pem = openssl_pkey_get_details($this->private)['key'];
    $input = Base64Url::encode((string) json_encode(['alg' => 'HS256', 'typ' => 'uah-sso+jwt', 'kid' => 'k1']))
      . '.' . Base64Url::encode((string) json_encode($this->claims()));
    $this->assertRefused('wrong_algorithm', $input . '.' . Base64Url::encode(hash_hmac('sha256', $input, $pem, TRUE)));
    $this->assertCount(0, $this->sent);
  }

  /**
   * Malformed tokens.
   */
  public function testMalformed(): void {
    foreach (['', 'abc', 'a.b', 'a.b.c.d', '!!.!!.!!', Base64Url::encode('nope') . '.e30.c2ln'] as $bad) {
      $this->assertRefused('malformed', $bad);
    }
    $this->assertRefused('malformed', $this->token([], ['kid' => NULL]));
  }

  /**
   * A site that isn't connected accepts nothing.
   */
  public function testNotConnected(): void {
    $this->config('useraccesshub.settings')->set('site_id', '')->save();
    $this->assertRefused('not_connected', $this->token());
  }

  /**
   * Signatures: wrong key, tampered claims, unknown and small keys.
   */
  public function testSignature(): void {
    $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $other);
    $this->assertRefused('bad_signature', $this->token([], [], $other));

    [$header, , $signature] = explode('.', $this->token());
    $tampered = $header . '.' . Base64Url::encode((string) json_encode(['sub' => 'uahu_admin'] + $this->claims())) . '.' . $signature;
    $this->assertRefused('bad_signature', $tampered);

    $this->assertRefused('unknown_key', $this->token([], ['kid' => 'k9']));

    $small = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $small);
    $this->verifier = $this->verifierWith([$this->jwkFor($small, 'small')]);
    $this->assertRefused('unknown_key', $this->token([], ['kid' => 'small'], $small));
  }

  /**
   * Hub → site requests are tied to their method, target and body.
   */
  public function testRequest(): void {
    $body = '{"changes":[]}';
    $claims = [
      'htm' => 'POST',
      'htu' => '/spoke/api/notifications',
      'bh' => Base64Url::encode(hash('sha256', $body, TRUE)),
    ];
    $token = $this->token($claims, ['typ' => 'uah-notify+jwt']);
    $this->assertSame('POST', $this->verifier->verifyRequest($this->request($token, $body), 'uah-notify+jwt')['htm']);

    $cases = [
      'body' => [$claims, '{"changes":[1]}', '/spoke/api/notifications'],
      'target' => [$claims, $body, '/spoke/api/roles'],
      'query' => [$claims, $body, '/spoke/api/notifications?x=1'],
      'method' => [['htm' => 'GET'] + $claims, $body, '/spoke/api/notifications'],
    ];
    foreach ($cases as $case => [$caseClaims, $caseBody, $target]) {
      $request = $this->request($this->token($caseClaims, ['typ' => 'uah-notify+jwt']), $caseBody, $target);
      try {
        $this->verifier->verifyRequest($request, 'uah-notify+jwt');
        $this->fail("Accepted a changed $case.");
      }
      catch (InvalidToken $e) {
        $this->assertSame('wrong_request', $e->reason, $case);
      }
    }

    $this->expectExceptionObject(new InvalidToken('malformed', 'No bearer token.'));
    $this->verifier->verifyRequest(Request::create('https://shop.example.com/spoke/api/notifications', 'POST', content: $body), 'uah-notify+jwt');
  }

  /**
   * Asserts a token is refused for a reason.
   *
   * @param string $reason
   *   The expected reason.
   * @param string $token
   *   The token.
   * @param array<string, string> $expect
   *   Claims that must match.
   */
  private function assertRefused(string $reason, string $token, array $expect = []): void {
    try {
      $this->verifier->verify($token, 'uah-sso+jwt', self::ORIGIN, $expect);
      $this->fail("Accepted a token that should be refused as $reason.");
    }
    catch (InvalidToken $e) {
      $this->assertSame($reason, $e->reason, $e->getMessage());
    }
  }

  /**
   * Good SSO claims.
   *
   * @return array<string, mixed>
   *   The claims.
   */
  private function claims(): array {
    return [
      'iss' => self::ISSUER,
      'aud' => self::ORIGIN,
      'site' => self::SITE,
      'sub' => 'uahu_person',
      'nonce' => 'n-123',
      'iat' => $this->clock->now,
      'exp' => $this->clock->now + 60,
      'jti' => bin2hex(random_bytes(8)),
    ];
  }

  /**
   * A signed token; NULL values leave a claim or header out.
   *
   * @param array<string, mixed> $claims
   *   Claims to change.
   * @param array<string, mixed> $header
   *   Header values to change.
   * @param \OpenSSLAsymmetricKey|null $key
   *   The signing key; the hub's by default.
   */
  private function token(array $claims = [], array $header = [], ?\OpenSSLAsymmetricKey $key = NULL): string {
    $header = array_filter($header + ['alg' => 'RS256', 'typ' => 'uah-sso+jwt', 'kid' => 'k1'], fn ($v) => $v !== NULL);
    $claims = array_filter($claims + $this->claims(), fn ($v) => $v !== NULL);
    $input = Base64Url::encode((string) json_encode($header)) . '.' . Base64Url::encode((string) json_encode($claims));
    openssl_sign($input, $signature, $key ?? $this->private, OPENSSL_ALGO_SHA256);
    return $input . '.' . Base64Url::encode($signature);
  }

  /**
   * A hub → site request.
   */
  private function request(string $token, string $body, string $target = '/spoke/api/notifications'): Request {
    $request = Request::create(self::ORIGIN . $target, 'POST', content: $body);
    $request->headers->set('Authorization', "Bearer $token");
    return $request;
  }

  /**
   * A JWK for a key.
   *
   * @return array<string, string>
   *   The JWK.
   */
  private function jwkFor(\OpenSSLAsymmetricKey $key, string $kid): array {
    $rsa = openssl_pkey_get_details($key)['rsa'];
    return [
      'kty' => 'RSA',
      'use' => 'sig',
      'alg' => 'RS256',
      'kid' => $kid,
      'n' => Base64Url::encode($rsa['n']),
      'e' => Base64Url::encode($rsa['e']),
    ];
  }

  /**
   * A verifier whose key set serves these keys.
   *
   * @param list<array<string, string>> $keys
   *   The JWKs.
   */
  private function verifierWith(array $keys): TokenVerifier {
    $responses = array_fill(0, 5, new Response(200, ['ETag' => '"1"'], (string) json_encode(['keys' => $keys])));
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->sent));
    $this->container->get('cache.default')->delete(KeySet::CID);
    $connection = new Connection($this->container->get('config.factory'));
    $keySet = new KeySet($connection, new Client(['handler' => $stack]), $this->container->get('cache.default'), $this->container->get('state'), $this->clock, new NullLogger());
    return new TokenVerifier(
      $connection,
      $keySet,
      $this->container->get('keyvalue.expirable'),
      $this->clock,
      $this->container->get('useraccesshub.origins'),
    );
  }

}
