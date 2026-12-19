<?php

declare(strict_types=1);

namespace Drupal\useraccesshub_test;

use GuzzleHttp\Promise\Create;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * A fake hub at https://api.hub.test, answered without the network.
 *
 * The test sets what it answers in state (see FakeHub in the module's
 * tests): the key set, and the code the connect exchange accepts with
 * the code challenge it must match. Every exchange request is recorded.
 */
final class FakeHubMiddleware {

  /**
   * The state.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  private $state;

  public const HOST = 'api.hub.test';
  public const STATE_KEYS = 'useraccesshub_test.keys';
  public const STATE_EXCHANGE = 'useraccesshub_test.exchange';
  public const STATE_REQUESTS = 'useraccesshub_test.requests';

  public function __construct(StateInterface $state) {
    $this->state = $state;
  }

  /**
   * The Guzzle middleware.
   */
  public function __invoke(): \Closure {
    return function (callable $handler): \Closure {
      return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
        if ($request->getUri()->getHost() !== self::HOST) {
          return $handler($request, $options);
        }
        $answer = $this->answer($request);
        // Guzzle promises 1.4 added Create; Drupal 9.0 has 1.3.
        // @phpstan-ignore function.deprecated
        return class_exists('GuzzleHttp\\Promise\\Create') ? Create::promiseFor($answer) : \GuzzleHttp\Promise\promise_for($answer);
      };
    };
  }

  /**
   * The fake hub's answer.
   */
  private function answer(RequestInterface $request): Response {
    $path = $request->getUri()->getPath();
    if ($request->getMethod() === 'GET' && $path === '/v1/hub/keys') {
      return $this->json(200, ['keys' => $this->state->get(self::STATE_KEYS, [])]);
    }
    if ($request->getMethod() === 'POST' && $path === '/v1/connect/exchange') {
      $body = json_decode((string) $request->getBody(), TRUE);
      $requests = $this->state->get(self::STATE_REQUESTS, []);
      $requests[] = $body;
      $this->state->set(self::STATE_REQUESTS, $requests);
      $exchange = $this->state->get(self::STATE_EXCHANGE, []);
      $verifier = is_array($body) && is_string($body['code_verifier'] ?? NULL) ? $body['code_verifier'] : '';
      $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, TRUE)), '+/', '-_'), '=');
      if (!is_array($body) || ($body['code'] ?? NULL) !== ($exchange['code'] ?? NULL) || $challenge !== ($exchange['challenge'] ?? NULL)) {
        return $this->json(400, [
          'type' => 'invalid_grant',
          'detail' => 'The connect code is wrong or was already used.',
        ]);
      }
      return $this->json(200, $exchange['answer']);
    }
    return $this->json(404, ['type' => 'not_found', 'detail' => "No $path here."]);
  }

  /**
   * A JSON response.
   *
   * @param int $status
   *   The status.
   * @param array<string, mixed> $body
   *   The body.
   */
  private function json(int $status, array $body): Response {
    // The site checks its clock against the Date of the key set's answer.
    return new Response($status, [
      'Content-Type' => 'application/json',
      'Date' => gmdate('D, d M Y H:i:s') . ' GMT',
    ], (string) json_encode($body));
  }

}
