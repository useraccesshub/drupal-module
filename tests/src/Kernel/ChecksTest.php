<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\KeySet;
use Drupal\useraccesshub\Origins;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;

/**
 * The connection's checks.
 *
 * @group useraccesshub
 */
#[CoversClass(Checks::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class ChecksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * The clock.
   */
  private FakeTime $clock;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'useraccesshub']);
    $this->config('useraccesshub.settings')->set('site_id', 'uahs_01HZZZZZZZZZZZZZZZZZZZZZZZ')->save();
    $this->clock = new FakeTime();
  }

  /**
   * Nothing run yet; then a good fetch with the clocks agreeing.
   */
  public function testHealthy(): void {
    $checks = $this->checks([$this->keys($this->clock->now - 1)]);
    $results = $checks->results();
    $this->assertSame('warning', $results['keys']['level']);
    $this->assertSame('warning', $results['clock']['level']);
    $this->assertSame('ok', $results['messages']['level'], 'Newly connected sites wait for a message.');
    $this->assertNull($checks->lastRun());

    $checks->cron();
    $this->assertSame($this->clock->now, $checks->lastRun());
    $results = $checks->results();
    $this->assertSame('ok', $results['keys']['level']);
    $this->assertSame('ok', $results['clock']['level']);
    $this->assertSame('Correct: within 1 second of the hub', (string) $results['clock']['value']);
    $this->assertSame('ok', $results['https']['level']);
    $this->assertSame('ok', Checks::worst($results));

    // Cron runs them again only after an hour.
    $this->clock->now += 1800;
    $checks->cron();
    $this->assertSame($this->clock->now - 1800, $checks->lastRun());
  }

  /**
   * A clock more than 30 seconds out is an error.
   */
  public function testClock(): void {
    $checks = $this->checks([$this->keys($this->clock->now + 47)]);
    $checks->run();
    $result = $checks->results()['clock'];
    $this->assertSame('error', $result['level']);
    $this->assertSame('47 seconds slow', (string) $result['value']);
    $this->assertStringContainsString('NTP', (string) $result['description']);

    $checks = $this->checks([$this->keys($this->clock->now - 31)]);
    $this->container->get('cache.default')->delete(KeySet::CID);
    $checks->run();
    $this->assertSame('31 seconds fast', (string) $checks->results()['clock']['value']);
  }

  /**
   * A failed fetch: a warning with old keys, an error with none.
   */
  public function testKeysFailing(): void {
    $failure = new ConnectException('Connection refused', new Psr7Request('GET', 'https://keys.useraccesshub.com/v1/keys.json'));
    $checks = $this->checks([$failure]);
    $checks->run();
    $this->assertSame('error', $checks->results()['keys']['level']);
    $this->assertStringContainsString('no keys yet', (string) $checks->results()['keys']['description']);

    $checks = $this->checks([$this->keys($this->clock->now), $failure]);
    $checks->run();
    $this->clock->now += 3600;
    $checks->run();
    $result = $checks->results()['keys'];
    $this->assertSame('warning', $result['level']);
    $this->assertStringContainsString('Connection refused', (string) $result['description']);
    $this->assertStringContainsString('keeps using the keys', (string) $result['description']);
  }

  /**
   * HTTPS on every registered public address; local ones may use http.
   */
  public function testHttps(): void {
    $origins = $this->container->get('useraccesshub.origins');
    $origins->add('https://shop.example.com');
    $origins->add('http://shop.ddev.site');
    $origins->add('http://localhost:8080');
    $checks = $this->checks([]);
    $this->assertSame('ok', $checks->results()['https']['level']);
    $origins->add('http://staging.example.com');
    $result = $checks->results()['https'];
    $this->assertSame('error', $result['level']);
    $this->assertStringContainsString('http://staging.example.com', (string) $result['description']);
    $this->assertStringNotContainsString('ddev', (string) $result['description']);
  }

  /**
   * Messages from the hub: a warning after 2 days without one.
   */
  public function testMessages(): void {
    $checks = $this->checks([]);
    $this->container->get('state')->set(Connector::STATE_CONNECTED, ['connected' => $this->clock->now]);
    $this->clock->now += 3 * 86400;
    $result = $checks->results()['messages'];
    $this->assertSame('warning', $result['level'], 'No message since connecting 3 days ago.');
    $this->assertStringContainsString('/spoke/api/', (string) $result['description']);

    $checks->recordMessage('package report');
    $this->assertSame('ok', $checks->results()['messages']['level']);
    $this->assertStringContainsString('package report', (string) $checks->results()['messages']['description']);

    $this->clock->now += 2 * 86400 + 1;
    $this->assertSame('None for 2 days', (string) $checks->results()['messages']['value']);
    $this->assertSame('warning', Checks::worst($checks->results()));
  }

  /**
   * Verification is recorded per address.
   */
  public function testVerified(): void {
    $checks = $this->checks([]);
    $this->assertNull($checks->verified('https://shop.example.com'));
    $checks->recordMessage('verification', 'https://Shop.example.com');
    $this->assertSame($this->clock->now, $checks->verified('https://shop.example.com'));
    $this->assertNull($checks->verified('https://other.example.com'));
  }

  /**
   * Local development addresses.
   */
  public function testIsLocal(): void {
    $locals = [
      'http://localhost',
      'http://localhost:8080',
      'http://127.0.0.1:8888',
      'https://shop.ddev.site',
      'https://shop.lndo.site',
      'http://shop.test',
    ];
    foreach ($locals as $local) {
      $this->assertTrue(Checks::isLocal($local), $local);
    }
    foreach (['https://shop.example.com', 'https://ddev.site.example.com', 'https://test.example.com'] as $public) {
      $this->assertFalse(Checks::isLocal($public), $public);
    }
  }

  /**
   * A key set response with the hub's Date.
   */
  private function keys(int $date): Response {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
    $rsa = openssl_pkey_get_details($key)['rsa'];
    $jwk = [
      'kty' => 'RSA',
      'use' => 'sig',
      'alg' => 'RS256',
      'kid' => 'k1',
      'n' => Base64Url::encode($rsa['n']),
      'e' => Base64Url::encode($rsa['e']),
    ];
    $headers = ['Date' => gmdate('D, d M Y H:i:s', $date) . ' GMT', 'ETag' => '"1"'];
    return new Response(200, $headers, (string) json_encode(['keys' => [$jwk]]));
  }

  /**
   * Checks with a fake key set server.
   *
   * @param list<\Psr\Http\Message\ResponseInterface|\Throwable> $responses
   *   Its answers.
   */
  private function checks(array $responses): Checks {
    $connection = new Connection($this->container->get('config.factory'));
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
    $keySet = new KeySet($connection, $client, $this->container->get('cache.default'), $this->container->get('state'), $this->clock, new NullLogger());
    return new Checks(
      $connection,
      $keySet,
      new Origins($this->container->get('state')),
      $this->container->get('state'),
      $this->clock,
      $this->container->get('date.formatter'),
      $this->container->get('string_translation'),
    );
  }

}
