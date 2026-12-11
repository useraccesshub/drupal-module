<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Functional;

use Drupal\Tests\useraccesshub\Traits\FakeHub;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * The hub's signed requests, over HTTP.
 *
 * @group useraccesshub
 */
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class SpokeApiTest extends HubTestBase {

  /**
   * Each endpoint answers; replays, forgeries and disconnected sites don't.
   */
  public function testEndpoints(): void {
    $this->connect();

    $this->assertJsonAnswer(200, ['site' => self::SITE, 'nonce' => 'n-1'], $this->send('verify', 'verify', '{"nonce":"n-1"}'));
    $editor = ['machine_name' => 'editor', 'label' => 'Editor', 'admin_level' => FALSE];
    $this->assertJsonAnswer(200, ['roles' => [$editor]], $this->send('roles', 'roles', '{}'));
    $packages = json_decode((string) $this->send('packages', 'packages', '{}')->getBody(), TRUE);
    $this->assertSame('drupal', $packages['platform']);
    $this->assertSame('core', $packages['packages'][0]['type']);

    $accounts = $this->container->get('useraccesshub.accounts');
    $jo = $accounts->signIn([
      'sub' => 'uahu_01jzzzzzzzzzzzzzzzzzzzzzjo',
      'email' => 'jo@example.com',
      'email_verified' => TRUE,
      'name' => 'Jo',
      'roles' => ['editor'],
      'version' => 1,
    ]);
    $change = ['sub' => 'uahu_01jzzzzzzzzzzzzzzzzzzzzzjo', 'version' => 2, 'blocked' => TRUE];
    $removal = (string) json_encode(['changes' => [$change]]);
    $this->assertJsonAnswer(200, ['received' => 1, 'applied' => 1], $this->send('notify', 'notifications', $removal));
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $this->assertTrue($storage->load($jo->id())->isBlocked());

    // A replay, a forgery, a token for another endpoint.
    $body = '{}';
    $authorization = $this->hub->authorization('roles', $this->origin(), self::SITE, $this->path('roles'), $body);
    $this->assertSame(200, $this->post('roles', $authorization, $body)->getStatusCode());
    $this->assertSame(401, $this->post('roles', $authorization, $body)->getStatusCode());
    $forged = (new FakeHub())->authorization('roles', $this->origin(), self::SITE, $this->path('roles'), $body);
    $this->assertSame(401, $this->post('roles', $forged, $body)->getStatusCode());
    $this->assertSame(401, $this->post('verify', $this->hub->authorization('roles', $this->origin(), self::SITE, $this->path('verify'), $body), $body)->getStatusCode());

    // Disconnected: the hub is told so.
    $this->config('useraccesshub.settings')->set('site_id', '')->save();
    $answer = $this->send('roles', 'roles', '{}');
    $this->assertSame(409, $answer->getStatusCode());
    $this->assertSame('not_connected', json_decode((string) $answer->getBody(), TRUE)['error']);
  }

  /**
   * Asserts a JSON answer.
   *
   * @param int $status
   *   The status expected.
   * @param array<string, mixed> $expected
   *   The body expected.
   * @param \Psr\Http\Message\ResponseInterface $response
   *   The response.
   */
  private function assertJsonAnswer(int $status, array $expected, ResponseInterface $response): void {
    $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame($expected, json_decode((string) $response->getBody(), TRUE));
  }

  /**
   * Sends a signed request.
   */
  private function send(string $message, string $endpoint, string $body): ResponseInterface {
    return $this->post($endpoint, $this->hub->authorization($message, $this->origin(), self::SITE, $this->path($endpoint), $body), $body);
  }

  /**
   * Posts to an endpoint.
   */
  private function post(string $endpoint, string $authorization, string $body): ResponseInterface {
    return $this->getHttpClient()->request('POST', $this->buildUrl('spoke/api/' . $endpoint), [
      'headers' => ['Authorization' => $authorization, 'Content-Type' => 'application/json'],
      'body' => $body,
      'http_errors' => FALSE,
    ]);
  }

  /**
   * An endpoint's path, as the site sees it.
   */
  private function path(string $endpoint): string {
    return (string) parse_url($this->buildUrl('spoke/api/' . $endpoint), PHP_URL_PATH);
  }

}
