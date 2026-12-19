<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub;

/**
 * What drupal_http_request() answers in tests (see useraccesshub_test).
 *
 * Either a queue of answers, in order, or the fake hub at
 * https://api.hub.test (FakeHub). Every request is recorded.
 */
final class FakeHttp {

  /**
   * The variables the test module reads.
   */
  const QUEUE = 'useraccesshub_test_queue';
  const SENT = 'useraccesshub_test_sent';
  const KEYS = 'useraccesshub_test_keys';
  const EXCHANGE = 'useraccesshub_test_exchange';

  /**
   * Sends drupal_http_request() to the test module.
   */
  public static function enable() {
    variable_set('drupal_http_request_function', 'useraccesshub_test_http_request');
    variable_set(self::SENT, []);
  }

  /**
   * Answers the next requests with these, in order.
   *
   * @param array<int, array<string, mixed>> $answers
   *   Each with code, headers (lowercase names), data and, for a failure
   *   to connect, a negative code and error.
   */
  public static function queue(array $answers) {
    variable_set(self::QUEUE, $answers);
  }

  /**
   * A JSON answer.
   *
   * @param int $code
   *   The status.
   * @param mixed $body
   *   The body, encoded as JSON; NULL for none.
   * @param array<string, string> $headers
   *   More headers, by lowercase name.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  public static function json(int $code, $body, array $headers = []): array {
    return [
      'code' => $code,
      'headers' => $headers + ['content-type' => 'application/json'],
      'data' => $body === NULL ? '' : (string) json_encode($body),
    ];
  }

  /**
   * The requests made so far.
   *
   * @return array<int, array{url: string, options: array<string, mixed>}>
   *   The URL and options of each.
   */
  public static function sent(): array {
    $sent = variable_get(self::SENT, []);
    return is_array($sent) ? $sent : [];
  }

}
