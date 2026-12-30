<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\useraccesshub\Jwt\InvalidToken;
use Drupal\useraccesshub\Jwt\TokenVerifier;

/**
 * The endpoints the hub calls (sso-protocol.md §3, §8-10).
 *
 * Each request carries a token signed by the hub and bound to its method,
 * path and body.
 */
final class SpokeApi {

  /**
   * The largest body accepted, in bytes.
   */
  const MAX_BYTES = 262144;

  /**
   * The most changes one notification may carry.
   */
  const MAX_CHANGES = 1000;

  /**
   * The verifier.
   *
   * @var \Drupal\useraccesshub\Jwt\TokenVerifier
   */
  private $verifier;

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The managed roles.
   *
   * @var \Drupal\useraccesshub\ManagedRoles
   */
  private $managedRoles;

  /**
   * The checks.
   *
   * @var \Drupal\useraccesshub\Checks
   */
  private $checks;

  /**
   * The accounts.
   *
   * @var \Drupal\useraccesshub\Accounts
   */
  private $accounts;

  /**
   * The packages.
   *
   * @var \Drupal\useraccesshub\Packages
   */
  private $packages;

  /**
   * The emergency stop.
   *
   * @var \Drupal\useraccesshub\Logouts
   */
  private $logouts;

  /**
   * Builds the endpoints.
   */
  public function __construct(TokenVerifier $verifier, Connection $connection, ManagedRoles $managedRoles, Checks $checks, Accounts $accounts, Packages $packages, Logouts $logouts) {
    $this->verifier = $verifier;
    $this->connection = $connection;
    $this->managedRoles = $managedRoles;
    $this->checks = $checks;
    $this->accounts = $accounts;
    $this->packages = $packages;
    $this->logouts = $logouts;
  }

  /**
   * Verifies a request, decodes its body and answers it.
   *
   * @param array{method: string, uri: string, origin: string, body: string, authorization: string} $request
   *   The request, as TokenVerifier::currentRequest() gives it.
   * @param string $message
   *   The endpoint: verify, roles, notify, packages or logout.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the JSON answer.
   */
  public function handle(array $request, string $message): array {
    if ($request['method'] !== 'POST') {
      return $this->error(405, 'method_not_allowed', 'Use POST.');
    }
    if (strlen($request['body']) > self::MAX_BYTES) {
      return $this->error(413, 'too_large', 'The body is too large.');
    }
    try {
      $claims = $this->verifier->verifyRequest($request, TokenVerifier::TYPES[$message]);
    }
    catch (InvalidToken $e) {
      if (in_array($e->reason, ['not_connected', 'wrong_site'], TRUE)) {
        return $this->error(409, 'not_connected', "This site isn't connected to User Access Hub as that site.");
      }
      watchdog('useraccesshub', 'Refused a @message request from the hub (@reason): @detail', [
        '@message' => $message,
        '@reason' => $e->reason,
        '@detail' => $e->getMessage(),
      ], WATCHDOG_WARNING);
      return $this->error(401, 'invalid_token', $e->reason);
    }
    $body = json_decode($request['body'], TRUE, 32);
    if (json_last_error() !== JSON_ERROR_NONE) {
      return $this->error(400, 'invalid_body', "The body isn't JSON.");
    }
    if (!is_array($body)) {
      return $this->error(400, 'invalid_body', 'The body must be a JSON object.');
    }
    switch ($message) {
      case 'verify':
        return $this->verify($body, $request['origin']);

      case 'roles':
        $this->managedRoles->recordRead();
        $this->checks->recordMessage('roles request');
        return [200, ['roles' => $this->managedRoles->report()]];

      case 'notify':
        return $this->notifications($body);

      case 'logout':
        return $this->logout($body, $claims['iat']);

      default:
        $this->checks->recordMessage('package report');
        return [200, ['platform' => 'drupal', 'platform_version' => VERSION, 'packages' => $this->packages->report()]];
    }
  }

  /**
   * Verification: proves the hub reached this address (§3).
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the JSON answer.
   */
  private function verify(array $body, string $origin): array {
    $nonce = $body['nonce'] ?? NULL;
    if (!is_string($nonce) || $nonce === '' || strlen($nonce) > 64) {
      return $this->error(400, 'invalid_body', 'Send a nonce.');
    }
    $this->checks->recordMessage('verification', $origin);
    return [200, ['site' => $this->connection->siteId(), 'nonce' => $nonce]];
  }

  /**
   * Notifications: removals and role changes (§9).
   *
   * The body is {"changes": [...]}, each the person's whole state on the
   * site; one older than what's already applied is ignored.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the JSON answer.
   */
  private function notifications(array $body): array {
    $changes = $body['changes'] ?? NULL;
    // A list: keys 0, 1, 2... in order.
    if (!is_array($changes) || array_values($changes) !== $changes || count($changes) > self::MAX_CHANGES) {
      return $this->error(400, 'invalid_body', 'Send changes as a list of at most ' . self::MAX_CHANGES . '.');
    }
    $applied = 0;
    foreach ($changes as $change) {
      if (is_array($change) && $this->accounts->applyChange($change)) {
        $applied++;
      }
    }
    $this->checks->recordMessage('notification');
    return [200, ['received' => count($changes), 'applied' => $applied]];
  }

  /**
   * An emergency stop: logs out everyone the hub logged in (§9).
   *
   * The body is {"before": <a time on the hub's clock>}.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the JSON answer.
   */
  private function logout(array $body, int $issued): array {
    $ended = $this->logouts->apply($body['before'] ?? NULL, $issued);
    if ($ended === NULL) {
      return $this->error(400, 'invalid_body', 'Send before as a Unix time that has passed.');
    }
    $this->checks->recordMessage('logout');
    return [200, ['ended' => $ended]];
  }

  /**
   * An error answer.
   *
   * @return array{0: int, 1: array{error: string, detail: string}}
   *   The status and the JSON answer.
   */
  private function error(int $status, string $error, string $detail): array {
    return [$status, ['error' => $error, 'detail' => $detail]];
  }

}
