<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\KeySet;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;

/**
 * Fetching and caching the hub's public keys.
 *
 * @group useraccesshub
 */
#[CoversClass(KeySet::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class KeySetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * Responses the fake hub gives, in order.
   */
  private MockHandler $hub;

  /**
   * Requests sent to the fake hub, with their answers.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: mixed, options: array<mixed>}>
   */
  private array $sent = [];

  /**
   * The time the key set sees.
   */
  private FakeTime $clock;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['useraccesshub']);
    $this->clock = new FakeTime();
  }

  /**
   * Keys are fetched once, then served from the cache for 5 minutes.
   */
  public function testCachesForFiveMinutes(): void {
    $keys = $this->keySet([$this->keys(['k1']), $this->keys(['k1', 'k2'])]);
    $this->assertSame('k1', $keys->key('k1')['kid']);
    $this->clock->now += KeySet::MAX_AGE - 1;
    $this->assertSame('k1', $keys->key('k1')['kid']);
    $this->assertSame(1, $this->sentCount());
    $this->assertSame('https://keys.useraccesshub.com/v1/keys.json', (string) $this->request(0)->getUri());

    $this->clock->now += 1;
    $keys->key('k1');
    $this->assertSame(2, $this->sentCount());
    $this->assertSame('"v1"', $this->request(1)->getHeaderLine('If-None-Match'));
  }

  /**
   * A 304 keeps the cached keys for another 5 minutes.
   */
  public function testNotModified(): void {
    $notModified = new Response(304, ['Date' => gmdate('D, d M Y H:i:s', $this->clock->now + 400) . ' GMT']);
    $keys = $this->keySet([$this->keys(['k1']), $notModified]);
    $keys->key('k1');
    $this->clock->now += KeySet::MAX_AGE;
    $this->assertSame('k1', $keys->key('k1')['kid']);
    $this->assertSame($this->clock->now, $keys->lastFetch()['fetched']);
    $this->assertSame($this->clock->now + 100, $keys->lastFetch()['date']);
    $this->clock->now += KeySet::MAX_AGE - 1;
    $keys->key('k1');
    $this->assertSame(2, $this->sentCount());
  }

  /**
   * An unknown kid refetches, but at most once a minute.
   */
  public function testUnknownKid(): void {
    $keys = $this->keySet([$this->keys(['k1']), $this->keys(['k1', 'k2']), $this->keys(['k1', 'k2'])]);
    $this->assertNull($keys->key('k2'), 'Not refetched in the same second as the first fetch.');
    $this->clock->now += 1;
    $this->assertSame('k2', $keys->key('k2')['kid'] ?? NULL);
    $this->assertSame(2, $this->sentCount());
    $this->assertNull($keys->key('k9'));
    $this->clock->now += KeySet::REFETCH_INTERVAL - 2;
    $this->assertNull($keys->key('k9'));
    $this->assertSame(2, $this->sentCount(), 'No refetch within a minute.');
    $this->clock->now += 2;
    $this->assertNull($keys->key('k9'));
    $this->assertSame(3, $this->sentCount());
  }

  /**
   * A failed fetch keeps the last good keys and retries after a minute.
   */
  public function testFailureKeepsKeys(): void {
    $keys = $this->keySet([
      $this->keys(['k1']),
      new ConnectException('Connection refused', new Request('GET', 'https://keys.useraccesshub.com')),
      new Response(500),
      $this->keys(['k1']),
    ]);
    $keys->key('k1');
    $this->clock->now += KeySet::MAX_AGE;
    $this->assertSame('k1', $keys->key('k1')['kid'], 'The old keys still work.');
    $this->assertSame('Connection refused', $keys->lastFetch()['error']);
    $this->clock->now += 30;
    $keys->key('k1');
    $this->assertSame(2, $this->sentCount(), 'No retry within a minute.');
    $this->clock->now += 30;
    $keys->key('k1');
    $this->assertSame('The hub answered 500.', $keys->lastFetch()['error']);
    $this->clock->now += KeySet::REFETCH_INTERVAL;
    $this->assertTrue($keys->refresh());
    $this->assertNull($keys->lastFetch()['error']);
  }

  /**
   * Only RS256 signing keys count; anything else isn't a key set.
   */
  public function testParse(): void {
    $jwks = [
      ['kty' => 'RSA', 'kid' => 'ok', 'n' => 'AQAB', 'e' => 'AQAB'],
      ['kty' => 'RSA', 'kid' => 'enc', 'use' => 'enc', 'n' => 'AQAB', 'e' => 'AQAB'],
      ['kty' => 'EC', 'kid' => 'ec', 'crv' => 'P-256', 'x' => 'a', 'y' => 'b'],
      ['kty' => 'RSA', 'kid' => 'hs', 'alg' => 'HS256', 'n' => 'AQAB', 'e' => 'AQAB'],
      ['kty' => 'RSA', 'n' => 'AQAB', 'e' => 'AQAB'],
    ];
    $keys = KeySet::parse((string) json_encode(['keys' => $jwks]));
    $this->assertSame(['ok'], array_keys($keys));
    $this->expectException(\UnexpectedValueException::class);
    KeySet::parse('{"nope": []}');
  }

  /**
   * A different keys URL (UAH_KEYS_URL, or a new connection) starts over.
   */
  public function testUrlChangeStartsOver(): void {
    $keys = $this->keySet([$this->keys(['k1']), $this->keys(['k2'])]);
    $keys->key('k1');
    $this->config('useraccesshub.settings')->set('keys_url', 'https://keys.example.com/keys.json')->save();
    $this->assertSame('k2', $keys->key('k2')['kid']);
    $this->assertSame('https://keys.example.com/keys.json', (string) $this->request(1)->getUri());
    $this->assertSame('', $this->request(1)->getHeaderLine('If-None-Match'));
  }

  /**
   * How many requests reached the fake hub.
   */
  private function sentCount(): int {
    return count($this->sent);
  }

  /**
   * A request the fake hub got.
   */
  private function request(int $index): RequestInterface {
    return $this->sent[$index]['request'];
  }

  /**
   * A key set client talking to a fake hub.
   *
   * @param list<\Psr\Http\Message\ResponseInterface|\Throwable> $responses
   *   What the hub answers.
   */
  private function keySet(array $responses): KeySet {
    $this->hub = new MockHandler($responses);
    $stack = HandlerStack::create($this->hub);
    $stack->push(Middleware::history($this->sent));
    return new KeySet(
      new Connection($this->container->get('config.factory')),
      new Client(['handler' => $stack]),
      $this->container->get('cache.default'),
      $this->container->get('state'),
      $this->clock,
      new NullLogger(),
    );
  }

  /**
   * A key set response with these kids.
   *
   * @param list<string> $kids
   *   The key IDs.
   */
  private function keys(array $kids): Response {
    $key = fn (string $kid) => [
      'kty' => 'RSA',
      'use' => 'sig',
      'alg' => 'RS256',
      'kid' => $kid,
      'n' => 'AQAB',
      'e' => 'AQAB',
    ];
    $headers = [
      'ETag' => '"v' . count($kids) . '"',
      'Date' => gmdate('D, d M Y H:i:s', $this->clock->now) . ' GMT',
    ];
    return new Response(200, $headers, (string) json_encode(['keys' => array_map($key, $kids)]));
  }

}
