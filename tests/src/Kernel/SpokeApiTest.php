<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\useraccesshub\Accounts;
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
 *
 * @group useraccesshub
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
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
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
    $accounts = $c->get('useraccesshub.accounts');
    $packages = $c->get('useraccesshub.packages');
    $this->controller = new SpokeApiController($verifier, $connection, $roles, $checks, $accounts, $packages, new NullLogger(), $c->get('useraccesshub.logouts'));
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
   * Notifications apply newer changes: role changes and removals.
   */
  public function testNotifications(): void {
    $accounts = $this->container->get('useraccesshub.accounts');
    $jo = $accounts->signIn([
      'sub' => 'uahu_0000000000000000000000000j',
      'email' => 'jo@example.com',
      'name' => 'Jo',
      'roles' => ['editor'],
      'version' => 2,
    ]);
    $sam = $accounts->signIn([
      'sub' => 'uahu_000000000000000000000000sa',
      'email' => 'sam@example.com',
      'name' => 'Sam',
      'roles' => [],
      'version' => 1,
    ]);
    $changes = [
      ['sub' => 'uahu_0000000000000000000000000j', 'version' => 1, 'roles' => []],
      ['sub' => 'uahu_000000000000000000000000sa', 'version' => 2, 'roles' => ['editor', 'author']],
      ['sub' => 'uahu_00000000000000000000000000', 'version' => 9, 'blocked' => TRUE],
    ];
    $body = (string) json_encode(['changes' => $changes]);
    $response = $this->controller->notifications($this->request('notify', $body));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['received' => 3, 'applied' => 1], $this->json($response));
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $this->assertTrue($storage->load($jo->id())?->hasRole('editor'), 'An older change was ignored.');
    $this->assertSame(['authenticated', 'editor'], $storage->load($sam->id())?->getRoles(), 'Only managed roles.');

    $removal = ['sub' => 'uahu_0000000000000000000000000j', 'version' => 3, 'blocked' => TRUE];
    $body = (string) json_encode(['changes' => [$removal]]);
    $this->controller->notifications($this->request('notify', $body));
    $storage->resetCache();
    $this->assertTrue($storage->load($jo->id())->isBlocked(), 'Removed: blocked, not deleted.');
    $this->assertSame('notification', $this->container->get('state')->get(Checks::STATE_LAST_MESSAGE)['type']);

    foreach (['{}', '{"changes": {"a": 1}}', (string) json_encode(['changes' => array_fill(0, 1001, [])])] as $bad) {
      $response = $this->controller->notifications($this->request('notify', $bad));
      $this->assertSame(400, $response->getStatusCode());
    }
  }

  /**
   * An emergency stop's logout.
   */
  public function testLogout(): void {
    $now = $this->clock->now;
    foreach (['{}', '{"before":"soon"}', '{"before":' . ($now + 3600) . '}'] as $bad) {
      $this->assertError(400, 'invalid_body', $this->controller->logout($this->request('logout', $bad)));
    }
    $this->assertError(401, 'invalid_token', $this->controller->logout($this->request('notify', '{"before":1}', NULL, '/spoke/api/logout')));
    $logouts = $this->container->get('useraccesshub.logouts');
    $this->assertFalse($logouts->covers(1));

    $response = $this->controller->logout($this->request('logout', '{"before":' . $now . '}'));
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['ended' => 0], $this->json($response));
    $this->assertTrue($logouts->covers($now));
    $this->assertSame('logout', $this->container->get('state')->get(Checks::STATE_LAST_MESSAGE)['type']);
  }

  /**
   * The package report.
   */
  public function testPackages(): void {
    $response = $this->controller->packages($this->request('packages', '{}'));
    $this->assertSame(200, $response->getStatusCode());
    $report = $this->json($response);
    $this->assertSame('drupal', $report['platform']);
    $this->assertSame(\Drupal::VERSION, $report['platform_version']);
    $core = $report['packages'][0];
    $this->assertSame(['name' => 'drupal', 'type' => 'core', 'version' => \Drupal::VERSION, 'custom' => FALSE], array_diff_key($core, ['includes' => TRUE]));
    $this->assertContains('system', $core['includes']);
    $this->assertContains('user', $core['includes']);
    $names = array_column($report['packages'], 'name');
    $this->assertContains('useraccesshub', $names);
    $this->assertSame('package report', $this->container->get('state')->get(Checks::STATE_LAST_MESSAGE)['type']);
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
    $endpoint = $message === 'notify' ? 'notifications' : $message;
    $claims = [
      'iss' => 'https://api.useraccesshub.com',
      'aud' => self::ORIGIN,
      'site' => $site,
      'htm' => 'POST',
      'htu' => $path ?? "/spoke/api/$endpoint",
      'bh' => Base64Url::encode(hash('sha256', $signedBody ?? $body, TRUE)),
      'iat' => $this->clock->now,
      'exp' => $this->clock->now + 60,
      'jti' => bin2hex(random_bytes(8)),
    ];
    $header = ['alg' => 'RS256', 'typ' => "uah-$message+jwt", 'kid' => 'k1'];
    $input = Base64Url::encode((string) json_encode($header)) . '.' . Base64Url::encode((string) json_encode($claims));
    openssl_sign($input, $signature, $this->private, OPENSSL_ALGO_SHA256);
    $request = Request::create(self::ORIGIN . "/spoke/api/$endpoint", 'POST', [], [], [], [], $body);
    $request->headers->set('Authorization', 'Bearer ' . $input . '.' . Base64Url::encode($signature));
    return $request;
  }

}
