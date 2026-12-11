<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\FakeTime;
use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Controller\SpokeApiController;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\Jwt\TokenVerifier;
use Drupal\useraccesshub\KeySet;
use Drupal\useraccesshub\ManagedRoles;
use Drupal\user\Entity\Role;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The hub's signed requests: verify and roles.
 */
#[CoversClass(SpokeApiController::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class SpokeApiTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  private const SITE = 'uahs_01hzzzzzzzzzzzzzzzzzzzzzzz';
  private const ORIGIN = 'https://shop.example.com';

  /**
   * The hub's private key.
   */
  private \OpenSSLAsymmetricKey $private;

  /**
   * The clock.
   */
  private FakeTime $clock;

  /**
   * The controller under test.
   */
  private SpokeApiController $controller;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'user', 'useraccesshub']);
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    Role::create(['id' => 'author', 'label' => 'Author'])->save();
    $this->config('useraccesshub.settings')->set('site_id', self::SITE)->set('roles', ['editor'])->save();
    $this->clock = new FakeTime();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
    $this->private = $key;
    $rsa = openssl_pkey_get_details($key)['rsa'];
    $jwk = [
      'kty' => 'RSA',
      'alg' => 'RS256',
      'kid' => 'k1',
      'n' => Base64Url::encode($rsa['n']),
      'e' => Base64Url::encode($rsa['e']),
    ];
    $keys = new Response(200, [], (string) json_encode(['keys' => [$jwk]]));
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([$keys]))]);
    $c = $this->container;
    $connection = new Connection($c->get('config.factory'));
    $keySet = new KeySet($connection, $client, $c->get('cache.default'), $c->get('state'), $this->clock, new NullLogger());
    $verifier = new TokenVerifier($connection, $keySet, $c->get('keyvalue.expirable'), $this->clock, $c->get('useraccesshub.origins'));
    $roles = new ManagedRoles($c->get('config.factory'), $c->get('entity_type.manager'), $c->get('state'), $this->clock);
    $checks = new Checks($connection, $keySet, $c->get('useraccesshub.origins'), $c->get('state'), $this->clock, $c->get('date.formatter'), $c->get('string_translation'));
    $this->controller = new SpokeApiController($verifier, $connection, $roles, $checks, new NullLogger());
  }

  /**
   * Verify answers the site ID and the nonce, and records the address.
   */
  public function testVerify(): void {
    $response = $this->controller->verify($this->request('verify', '{"nonce":"n-123"}'));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['site' => self::SITE, 'nonce' => 'n-123'], $this->json($response));
    $this->assertTrue($this->container->get('useraccesshub.origins')->isRegistered(self::ORIGIN));
    $verified = $this->container->get('state')->get(Checks::STATE_VERIFIED);
    $this->assertSame($this->clock->now, $verified[self::ORIGIN]);

    $this->assertSame(400, $this->controller->verify($this->request('verify', '{}'))->getStatusCode());
    $this->assertSame(400, $this->controller->verify($this->request('verify', '[1'))->getStatusCode());
  }

  /**
   * Roles answers the managed roles and records the read.
   */
  public function testRoles(): void {
    $response = $this->controller->roles($this->request('roles', '{}'));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['roles' => [['machine_name' => 'editor', 'label' => 'Editor', 'admin_level' => FALSE]]], $this->json($response));
    $this->assertSame($this->clock->now, $this->container->get('state')->get(ManagedRoles::STATE_READ));
    $this->assertSame('roles request', $this->container->get('state')->get(Checks::STATE_LAST_MESSAGE)['type']);
  }

  /**
   * One typ per endpoint; the token is for this method, path and body.
   */
  public function testRefusals(): void {
    $this->assertError(401, 'invalid_token', $this->controller->roles($this->request('verify', '{}')));
    $this->assertError(401, 'invalid_token', $this->controller->verify($this->request('verify', '{"nonce":"a"}', '{"nonce":"b"}')));
    $this->assertError(401, 'invalid_token', $this->controller->verify($this->request('verify', '{"nonce":"a"}', NULL, '/spoke/api/roles')));
    $unsigned = Request::create(self::ORIGIN . '/spoke/api/roles', 'POST', [], [], [], [], '{}');
    $this->assertError(401, 'invalid_token', $this->controller->roles($unsigned));

    // Replays are refused.
    $request = $this->request('roles', '{}');
    $this->assertSame(200, $this->controller->roles($request)->getStatusCode());
    $this->assertError(401, 'invalid_token', $this->controller->roles($request));

    $this->assertError(413, 'too_large', $this->controller->roles($this->request('roles', str_repeat(' ', SpokeApiController::MAX_BYTES + 1))));
  }

  /**
   * A disconnected site, or one connected as another site, says so.
   */
  public function testNotConnected(): void {
    $this->assertError(409, 'not_connected', $this->controller->roles($this->request('roles', '{}', NULL, NULL, 'uahs_01hyyyyyyyyyyyyyyyyyyyyyyy')));
    $this->config('useraccesshub.settings')->set('site_id', '')->save();
    $this->assertError(409, 'not_connected', $this->controller->roles($this->request('roles', '{}')));
  }

  /**
   * Asserts an error answer.
   */
  private function assertError(int $status, string $error, JsonResponse $response): void {
    $this->assertSame($status, $response->getStatusCode());
    $this->assertSame($error, $this->json($response)['error'] ?? NULL);
  }

  /**
   * A response's JSON.
   *
   * @return array<string, mixed>
   *   The decoded body.
   */
  private function json(JsonResponse $response): array {
    return json_decode((string) $response->getContent(), TRUE);
  }

  /**
   * A signed hub request.
   *
   * @param string $message
   *   The message, verify or roles: the typ and, by default, the path.
   * @param string $body
   *   The body sent.
   * @param string|null $signedBody
   *   The body the token is for; the same by default.
   * @param string|null $path
   *   The path the token is for; the endpoint's by default.
   * @param string $site
   *   The token's site.
   */
  private function request(string $message, string $body, ?string $signedBody = NULL, ?string $path = NULL, string $site = self::SITE): Request {
    $claims = [
      'iss' => 'https://api.useraccesshub.com',
      'aud' => self::ORIGIN,
      'site' => $site,
      'htm' => 'POST',
      'htu' => $path ?? "/spoke/api/$message",
      'bh' => Base64Url::encode(hash('sha256', $signedBody ?? $body, TRUE)),
      'iat' => $this->clock->now,
      'exp' => $this->clock->now + 60,
      'jti' => bin2hex(random_bytes(8)),
    ];
    $header = ['alg' => 'RS256', 'typ' => "uah-$message+jwt", 'kid' => 'k1'];
    $input = Base64Url::encode((string) json_encode($header)) . '.' . Base64Url::encode((string) json_encode($claims));
    openssl_sign($input, $signature, $this->private, OPENSSL_ALGO_SHA256);
    $request = Request::create(self::ORIGIN . "/spoke/api/$message", 'POST', [], [], [], [], $body);
    $request->headers->set('Authorization', 'Bearer ' . $input . '.' . Base64Url::encode($signature));
    return $request;
  }

}
