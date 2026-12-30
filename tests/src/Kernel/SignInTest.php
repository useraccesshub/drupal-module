<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\Jwt\TokenVerifier;
use Drupal\useraccesshub\KeySet;
use Drupal\useraccesshub\SignIn;
use Drupal\useraccesshub\SignInRefused;
use Drupal\user\Entity\Role;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * Signing in through the hub: start, state cookie, token, changes.
 *
 * @group useraccesshub
 */
#[CoversClass(SignIn::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class SignInTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  private const SITE = 'uahs_01hzzzzzzzzzzzzzzzzzzzzzzz';
  private const ORIGIN = 'https://shop.example.com';
  private const JO = 'uahu_0000000000000000000000000j';

  /**
   * The hub's private key.
   */
  private \OpenSSLAsymmetricKey $private;

  /**
   * The clock.
   */
  private FakeTime $clock;

  /**
   * The service under test.
   */
  private SignIn $signIn;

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
    $this->config('useraccesshub.settings')->set('site_id', self::SITE)->set('roles', ['editor'])->set('redirect', '/welcome')->save();
    $this->container->get('useraccesshub.origins')->add(self::ORIGIN);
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
    $this->signIn = new SignIn(
      $connection,
      $c->get('useraccesshub.connector'),
      $verifier,
      $c->get('useraccesshub.accounts'),
      $c->get('keyvalue.expirable'),
      $c->get('config.factory'),
      $this->clock,
      new NullLogger(),
      $c->get('useraccesshub.logouts'),
    );
  }

  /**
   * Start, then the hub's POST: the account to log in.
   */
  public function testSignIn(): void {
    $start = $this->signIn->start(Request::create(self::ORIGIN . '/spoke/login?return_to=/node/7%3Fx%3D1'));
    $this->assertStringStartsWith('https://www.useraccesshub.com/sso?', $start['url']);
    parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
    $this->assertSame(self::SITE, $query['site']);
    $this->assertSame(self::ORIGIN, $query['origin']);
    $this->assertSame('/node/7?x=1', $query['return_to']);

    $cookie = $start['cookie'];
    $this->assertSame(SignIn::COOKIE, $cookie->getName());
    $this->assertSame($query['state'], $cookie->getValue());
    $this->assertSame('/spoke/sso', $cookie->getPath());
    $this->assertTrue($cookie->isSecure());
    $this->assertTrue($cookie->isHttpOnly());
    $this->assertSame(Cookie::SAMESITE_NONE, $cookie->getSameSite());
    $this->assertSame($this->clock->now + 600, $cookie->getExpiresTime());

    $token = $this->token(['nonce' => $query['nonce'], 'roles' => ['editor']]);
    $result = $this->signIn->finish($this->post($query['state'], $token));
    $this->assertSame('Jo Bloggs', $result['account']->getAccountName());
    $this->assertTrue($result['account']->hasRole('editor'));
    $this->assertSame('/node/7?x=1', $result['return_to'], 'The stored return_to, not the posted one.');
    $this->assertSame($this->clock->now, $result['iat']);

    // The state was used.
    $this->assertRefused('expired', $this->post($query['state'], $this->token(['nonce' => $query['nonce']])));
  }

  /**
   * The state must match the cookie, the nonce the state.
   */
  public function testBinding(): void {
    [$state, $nonce] = $this->started();
    $token = $this->token(['nonce' => $nonce]);
    $this->assertRefused('expired', $this->post($state, $token, 'other-state'));
    $this->assertRefused('expired', $this->post($state, $token, NULL));
    $this->assertRefused('expired', $this->post('', $token, ''));

    [$state] = $this->started();
    $this->assertRefused('invalid', $this->post($state, $this->token(['nonce' => 'someone else\'s'])));

    // Started at one environment, posted to another.
    $this->container->get('useraccesshub.origins')->add('https://other.example.com');
    [$state, $nonce] = $this->started();
    $token = $this->token(['nonce' => $nonce]);
    $this->assertRefused('expired', $this->post($state, $token, $state, 'https://other.example.com'));

    // Ten minutes, then gone.
    [$state, $nonce] = $this->started();
    $this->container->get('database')->update('key_value_expire')
      ->fields(['expire' => 1])->condition('collection', SignIn::COLLECTION)->execute();
    $this->assertRefused('expired', $this->post($state, $this->token(['nonce' => $nonce])));
  }

  /**
   * Bad tokens, and addresses that can't use the hub.
   */
  public function testRefusals(): void {
    [$state, $nonce] = $this->started();
    $this->assertRefused('invalid', $this->post($state, $this->token(['nonce' => $nonce], 'uah-notify+jwt')));
    [$state] = $this->started();
    $this->assertRefused('invalid', $this->post($state, 'not a token'));

    $this->container->get('useraccesshub.origins')->clear();
    try {
      $this->signIn->start(Request::create(self::ORIGIN . '/spoke/login'));
      $this->fail('Started at an address that isn\'t connected.');
    }
    catch (SignInRefused $e) {
      $this->assertSame('unregistered', $e->reason);
      $this->assertStringContainsString(self::ORIGIN, $e->getMessage());
    }
    $this->config('useraccesshub.settings')->set('site_id', '')->save();
    $this->expectExceptionObject(new SignInRefused('not_connected', "This site isn't connected to User Access Hub."));
    $this->signIn->start(Request::create(self::ORIGIN . '/spoke/login'));
  }

  /**
   * Piggybacked changes are applied, the person's own state last.
   */
  public function testChanges(): void {
    [$state, $nonce] = $this->started();
    $token = $this->token(['nonce' => $nonce, 'roles' => ['editor'], 'version' => 2]);
    $first = $this->signIn->finish($this->post($state, $token));
    $sam = $this->container->get('useraccesshub.accounts')->signIn([
      'sub' => 'uahu_000000000000000000000000sa',
      'email' => 'sam@example.com',
      'name' => 'Sam',
      'roles' => ['editor'],
      'version' => 1,
    ]);

    [$state, $nonce] = $this->started();
    $changes = [
      ['sub' => 'uahu_000000000000000000000000sa', 'version' => 2, 'blocked' => TRUE],
      ['sub' => self::JO, 'version' => 3, 'roles' => []],
      'junk',
    ];
    $token = $this->token(['nonce' => $nonce, 'roles' => ['editor'], 'version' => 3, 'changes' => $changes]);
    $result = $this->signIn->finish($this->post($state, $token));
    $this->assertSame($first['account']->id(), $result['account']->id());
    $this->assertTrue($result['account']->hasRole('editor'), 'The token\'s own state wins at the same version.');
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $this->assertFalse($storage->load($sam->id())?->isActive(), 'Sam was removed.');
  }

  /**
   * An emergency stop: from the token, or already known.
   */
  public function testLoggedOut(): void {
    $now = $this->clock->now;
    $logouts = $this->container->get('useraccesshub.logouts');
    // A stop this site wasn't told about comes with the next login.
    [$state, $nonce] = $this->started();
    $this->signIn->finish($this->post($state, $this->token(['nonce' => $nonce, 'logout_before' => $now - 1])));
    $this->assertTrue($logouts->covers($now - 1));
    $this->assertFalse($logouts->covers($now), 'The new login isn\'t ended.');

    // One that isn't valid is ignored.
    [$state, $nonce] = $this->started();
    $this->signIn->finish($this->post($state, $this->token(['nonce' => $nonce, 'logout_before' => $now + 9999])));
    $this->assertFalse($logouts->covers($now));

    // A token from just before the stop is no use after it.
    $logouts->apply($now, $now);
    [$state, $nonce] = $this->started();
    $changes = [['sub' => self::JO, 'version' => 2, 'blocked' => TRUE]];
    $this->assertRefused('logged_out', $this->post($state, $this->token(['nonce' => $nonce, 'changes' => $changes])));
    $this->clock->now++;
    [$state, $nonce] = $this->started();
    $this->signIn->finish($this->post($state, $this->token(['nonce' => $nonce])));
  }

  /**
   * The return path: only paths on this site.
   */
  public function testReturnTo(): void {
    $this->assertSame('/node/1', $this->signIn->returnTo('/node/1'));
    foreach (['//evil.example.com', 'https://evil.example.com', '/\\evil', 'node/1', NULL, ['x'], '/a b'] as $bad) {
      $this->assertSame('/welcome', $this->signIn->returnTo($bad));
    }
  }

  /**
   * Starts a sign-in.
   *
   * @return array{0: string, 1: string}
   *   The state and nonce.
   */
  private function started(): array {
    $start = $this->signIn->start(Request::create(self::ORIGIN . '/spoke/login'));
    parse_str((string) parse_url($start['url'], PHP_URL_QUERY), $query);
    $this->assertIsString($query['state']);
    $this->assertIsString($query['nonce']);
    return [$query['state'], $query['nonce']];
  }

  /**
   * The hub's POST to the SSO endpoint.
   */
  private function post(string $state, string $token, ?string $cookie = 'same', string $origin = self::ORIGIN): Request {
    $cookies = $cookie === NULL ? [] : [SignIn::COOKIE => $cookie === 'same' ? $state : $cookie];
    $body = ['token' => $token, 'state' => $state, 'return_to' => '//evil.example.com'];
    return Request::create($origin . '/spoke/sso', 'POST', $body, $cookies);
  }

  /**
   * A signed SSO token for Jo.
   *
   * @param array<string, mixed> $claims
   *   Claims to change.
   * @param string $type
   *   The typ.
   */
  private function token(array $claims, string $type = 'uah-sso+jwt'): string {
    $claims += [
      'iss' => 'https://api.useraccesshub.com',
      'aud' => self::ORIGIN,
      'site' => self::SITE,
      'sub' => self::JO,
      'email' => 'jo@example.com',
      'email_verified' => TRUE,
      'name' => 'Jo Bloggs',
      'roles' => [],
      'version' => 1,
      'changes' => [],
      'iat' => $this->clock->now,
      'exp' => $this->clock->now + 60,
      'jti' => bin2hex(random_bytes(8)),
    ];
    $header = ['alg' => 'RS256', 'typ' => $type, 'kid' => 'k1'];
    $input = Base64Url::encode((string) json_encode($header)) . '.' . Base64Url::encode((string) json_encode($claims));
    openssl_sign($input, $signature, $this->private, OPENSSL_ALGO_SHA256);
    return $input . '.' . Base64Url::encode($signature);
  }

  /**
   * Asserts finishing is refused for a reason.
   */
  private function assertRefused(string $reason, Request $request): void {
    try {
      $this->signIn->finish($request);
      $this->fail("Signed in when it should be refused as $reason.");
    }
    catch (SignInRefused $e) {
      $this->assertSame($reason, $e->reason, $e->getMessage());
    }
  }

}
