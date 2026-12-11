<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\useraccesshub\Connect\ConnectFailed;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\Base64Url;
use Drupal\useraccesshub\Origins;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * The Connect button's start and callback.
 *
 * @group useraccesshub
 */
#[CoversClass(Connector::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class ConnectorTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  private const SITE = 'uahs_01HZZZZZZZZZZZZZZZZZZZZZZZ';

  /**
   * The admin connecting.
   */
  private UserInterface $admin;

  /**
   * The clock.
   */
  private FakeTime $clock;

  /**
   * Requests to the fake hub.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, response: \Psr\Http\Message\ResponseInterface|null, error: mixed, options: array<mixed>}>
   */
  private array $sent = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'useraccesshub']);
    $this->container->get('router.builder')->rebuild();
    $this->config('system.site')->set('name', 'Acme <News>')->save();
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    Role::create(['id' => 'reviewer', 'label' => 'Reviewer'])->save();
    $this->config('useraccesshub.settings')->set('roles', ['editor', 'gone', 'reviewer'])->save();
    $this->admin = $this->createUser([], 'admin');
    $this->clock = new FakeTime();
  }

  /**
   * Start sends the browser to the hub with state and a PKCE challenge.
   */
  public function testStart(): void {
    $url = $this->connector([])->start($this->admin, Request::create('https://shop.example.com/admin'));
    $this->assertStringStartsWith('https://www.useraccesshub.com/connect?', $url);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->assertSame('https://shop.example.com', $query['origin']);
    $this->assertSame('/useraccesshub/connect', $query['callback']);
    $this->assertSame('S256', $query['code_challenge_method']);
    $this->assertSame('Acme <News>', $query['name']);
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['state']);

    $started = $this->container->get('keyvalue.expirable')->get(Connector::COLLECTION)->get($query['state']);
    $this->assertSame((int) $this->admin->id(), $started['uid']);
    $this->assertSame($query['code_challenge'], Base64Url::encode(hash('sha256', $started['verifier'], TRUE)));
    $this->assertSame(1_800_000_000 + 3600, $this->container->get('state')->get(Connector::STATE_PENDING)['expires']);
  }

  /**
   * The callback exchanges the code and stores the connection.
   */
  public function testFinish(): void {
    $connector = $this->connector([$this->exchanged()]);
    $state = $this->started($connector);
    $result = $connector->finish($this->admin, $this->callbackRequest(['state' => $state, 'code' => 'uahc_code']));
    $this->assertSame(self::SITE, $result['site']);

    $sent = json_decode((string) $this->request(0)->getBody(), TRUE);
    $this->assertSame('https://api.useraccesshub.com/v1/connect/exchange', (string) $this->request(0)->getUri());
    $this->assertSame('uahc_code', $sent['code']);
    $this->assertSame('drupal', $sent['platform']);
    $this->assertSame(\Drupal::VERSION, $sent['platform_version']);
    $this->assertSame([
      ['machine_name' => 'editor', 'label' => 'Editor', 'admin_level' => FALSE],
      ['machine_name' => 'reviewer', 'label' => 'Reviewer', 'admin_level' => FALSE],
    ], $sent['roles']);
    $started = $this->container->get('keyvalue.expirable')->get(Connector::COLLECTION);
    $this->assertNull($started->get($state), 'The state is used once.');

    $connection = $this->container->get('useraccesshub.connection');
    $this->assertSame(self::SITE, $connection->siteId());
    $this->assertSame('https://api.useraccesshub.com', $connection->issuer());
    $this->assertSame('https://keys.useraccesshub.com/v1/keys.json', $connection->keysUrl());
    $this->assertSame('https://www.useraccesshub.com/hub/uahg_1/sites/' . self::SITE, $this->container->get('state')->get(Connector::STATE_CONNECTED)['hub_url']);
    $this->assertNull($this->container->get('state')->get(Connector::STATE_PENDING));

    $this->assertFailed('expired', $connector, ['state' => $state, 'code' => 'uahc_code']);
  }

  /**
   * Wrong, foreign or missing state; a decline; a refused or failed exchange.
   */
  public function testFailures(): void {
    $connector = $this->connector([
      new Response(400, [], (string) json_encode(['detail' => 'The connect code is wrong, used or expired. Connect again from the site.'])),
      new ConnectException('Connection refused', new Psr7Request('POST', 'https://api.useraccesshub.com')),
      new Response(200, [], '{"site": "nope"}'),
    ]);
    $this->assertFailed('expired', $connector, ['state' => 'made-up', 'code' => 'uahc_code']);
    $this->assertFailed('expired', $connector, ['code' => 'uahc_code']);

    $other = $this->createUser([], 'other');
    $state = $this->started($connector);
    try {
      $connector->finish($other, $this->callbackRequest(['state' => $state, 'code' => 'uahc_code']));
      $this->fail('Another admin finished the connection.');
    }
    catch (ConnectFailed $e) {
      $this->assertSame('expired', $e->reason);
    }

    $this->assertFailed('declined', $connector, ['state' => $this->started($connector), 'error' => 'access_denied']);
    $this->assertTrue($this->container->get('state')->get(Connector::STATE_PENDING)['declined']);
    $this->assertFailed('invalid', $connector, ['state' => $this->started($connector)]);
    $this->assertFailed('refused', $connector, ['state' => $this->started($connector), 'code' => 'uahc_code'], 'The connect code is wrong');
    $this->assertFailed('unreachable', $connector, ['state' => $this->started($connector), 'code' => 'uahc_code']);
    $this->assertFailed('refused', $connector, ['state' => $this->started($connector), 'code' => 'uahc_code'], 'expected format');
    $this->assertFalse($this->container->get('useraccesshub.connection')->isConnected());
  }

  /**
   * The request waiting for approval, a decline, and Start again.
   */
  public function testPending(): void {
    $connector = $this->connector([]);
    $this->assertNull($connector->pending('https://shop.example.com'));
    $first = $this->started($connector);
    $pending = $connector->pending('https://shop.example.com');
    $this->assertNotNull($pending);
    $this->assertSame($first, $pending['state']);
    $this->assertStringContainsString("state=$first", $pending['url']);
    $this->assertNull($connector->pending('https://staging.example.com'), 'Waiting only at the address that started it.');

    // Start again throws the first request away.
    $second = $this->started($connector);
    $this->assertSame($second, $connector->pending('https://shop.example.com')['state'] ?? NULL);
    $this->assertFailed('expired', $connector, ['state' => $first, 'code' => 'uahc_code']);

    // A decline is shown until it expires.
    $this->assertFailed('declined', $connector, ['state' => $second, 'error' => 'access_denied']);
    $this->assertTrue($connector->pending('https://shop.example.com')['declined'] ?? NULL);
    $this->clock->now += Connector::LIFETIME;
    $this->assertNull($connector->pending('https://shop.example.com'));

    $this->started($connector);
    $connector->discardPending();
    $this->assertNull($connector->pending('https://shop.example.com'));
  }

  /**
   * Uninstalling removes started connections and the connection's state.
   */
  public function testUninstall(): void {
    $connector = $this->connector([$this->exchanged()]);
    $this->installSchema('user', ['users_data']);
    $query = ['state' => $this->started($connector), 'code' => 'uahc_code'];
    $connector->finish($this->admin, $this->callbackRequest($query));
    $state = $this->started($connector);
    $this->container->get('module_installer')->uninstall(['useraccesshub']);
    $this->assertNull($this->container->get('keyvalue.expirable')->get(Connector::COLLECTION)->get($state));
    $this->assertNull($this->container->get('state')->get(Connector::STATE_PENDING));
    $this->assertNull($this->container->get('state')->get(Connector::STATE_CONNECTED));
    $this->assertNull($this->container->get('state')->get(Origins::STATE));
  }

  /**
   * A copied site ID: this address isn't connected until it's connected.
   */
  public function testConnectThisEnvironment(): void {
    $connector = $this->connector([$this->exchanged(), $this->exchanged()]);
    $this->assertSame('not_connected', $connector->status('https://shop.example.com'));

    // Connected at production.
    $query = ['state' => $this->started($connector), 'code' => 'uahc_code'];
    $result = $connector->finish($this->admin, $this->callbackRequest($query));
    $this->assertFalse($result['environment']);
    $this->assertSame('connected', $connector->status('https://shop.example.com'));
    $this->assertSame('connected', $connector->status('https://SHOP.example.com'));

    // The database is copied to staging: same site ID, new address.
    $staging = Request::create('https://staging.shop.example.com/admin');
    $this->assertSame('unregistered', $connector->status('https://staging.shop.example.com'));
    $url = $connector->start($this->admin, $staging);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->assertSame(self::SITE, $query['site'], 'Connect this environment sends the site ID.');
    $this->assertSame('https://staging.shop.example.com', $query['origin']);

    $callback = ['state' => $query['state'], 'code' => 'uahc_code'];
    $result = $connector->finish($this->admin, $this->callbackRequest($callback));
    $this->assertTrue($result['environment']);
    $this->assertSame('connected', $connector->status('https://staging.shop.example.com'));
    $this->assertSame('connected', $connector->status('https://shop.example.com'));
    $this->assertSame('unregistered', $connector->status('https://other.example.com'));
    $this->assertSame(['https://shop.example.com', 'https://staging.shop.example.com'], $this->container->get('useraccesshub.origins')->all());
  }

  /**
   * The list of addresses is capped; the oldest go first.
   */
  public function testOriginsCap(): void {
    $origins = $this->container->get('useraccesshub.origins');
    for ($i = 0; $i < 60; $i++) {
      $origins->add("https://e$i.example.com");
    }
    $this->assertCount(50, $origins->all());
    $this->assertFalse($origins->isRegistered('https://e9.example.com'));
    $this->assertTrue($origins->isRegistered('https://e59.example.com'));
  }

  /**
   * A non-production hub: www from UAH_HUB_URL, the exchange at its API.
   */
  public function testNonProductionHub(): void {
    $connection = new Connection($this->container->get('config.factory'), ['hub' => 'https://api.useraccesshub.com.ddev.site']);
    $connector = $this->connector([$this->exchanged()], $connection);
    $url = $connector->start($this->admin, Request::create('https://shop.ddev.site/admin'));
    $this->assertStringStartsWith('https://useraccesshub.com.ddev.site/connect?', $url);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $connector->finish($this->admin, $this->callbackRequest(['state' => $query['state'], 'code' => 'uahc_code']));
    $this->assertSame('https://api.useraccesshub.com.ddev.site/v1/connect/exchange', (string) $this->request(0)->getUri());
  }

  /**
   * Asserts the callback fails for a reason.
   *
   * @param string $reason
   *   The reason.
   * @param \Drupal\useraccesshub\Connect\Connector $connector
   *   The connector.
   * @param array<string, string> $query
   *   The callback's query.
   * @param string $message
   *   Part of the message, if it matters.
   */
  private function assertFailed(string $reason, Connector $connector, array $query, string $message = ''): void {
    try {
      $connector->finish($this->admin, $this->callbackRequest($query));
      $this->fail("Finished when it should fail as $reason.");
    }
    catch (ConnectFailed $e) {
      $this->assertSame($reason, $e->reason, $e->getMessage());
      $this->assertStringContainsString($message, $e->getMessage());
    }
  }

  /**
   * Starts a connection and returns its state.
   */
  private function started(Connector $connector): string {
    parse_str((string) parse_url($connector->start($this->admin, Request::create('https://shop.example.com/admin')), PHP_URL_QUERY), $query);
    $this->assertIsString($query['state']);
    return $query['state'];
  }

  /**
   * The callback request.
   *
   * @param array<string, string> $query
   *   Its query.
   */
  private function callbackRequest(array $query): Request {
    return Request::create('https://shop.example.com/useraccesshub/connect', 'GET', $query);
  }

  /**
   * The hub's answer to a good exchange.
   */
  private function exchanged(): Response {
    return new Response(200, [], (string) json_encode([
      'site' => self::SITE,
      'environment' => 'uahe_1',
      'group' => 'uahg_1',
      'issuer' => 'https://api.useraccesshub.com',
      'keys_url' => 'https://keys.useraccesshub.com/v1/keys.json',
      'hub_url' => 'https://www.useraccesshub.com/hub/uahg_1/sites/' . self::SITE,
    ]));
  }

  /**
   * A request the fake hub got.
   */
  private function request(int $index): RequestInterface {
    return $this->sent[$index]['request'];
  }

  /**
   * A connector talking to a fake hub.
   *
   * @param list<\Psr\Http\Message\ResponseInterface|\Throwable> $responses
   *   The hub's answers.
   * @param \Drupal\useraccesshub\Connection|null $connection
   *   The connection; production by default.
   */
  private function connector(array $responses, ?Connection $connection = NULL): Connector {
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($this->sent));
    return new Connector(
      $connection ?? new Connection($this->container->get('config.factory')),
      $this->container->get('config.factory'),
      $this->container->get('keyvalue.expirable'),
      $this->container->get('state'),
      new Client(['handler' => $stack]),
      $this->container->get('extension.list.module'),
      $this->clock,
      new NullLogger(),
      $this->container->get('useraccesshub.origins'),
      $this->container->get('useraccesshub.managed_roles'),
    );
  }

}
