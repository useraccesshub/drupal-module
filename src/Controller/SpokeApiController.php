<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Jwt\InvalidToken;
use Drupal\useraccesshub\Jwt\TokenVerifier;
use Drupal\useraccesshub\Logouts;
use Drupal\useraccesshub\ManagedRoles;
use Drupal\useraccesshub\Packages;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * The hub's signed requests: /spoke/api/{endpoint} (sso-protocol.md §5, §13).
 *
 * Each endpoint takes exactly one typ, and the JWT in Authorization:
 * Bearer must be for this method, path and body. A site that isn't
 * connected, or is connected as another site, answers 409 not_connected,
 * which tells the hub the site was disconnected. Other bad tokens answer
 * 401; a bad body 400.
 */
final class SpokeApiController extends ControllerBase {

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
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $logger;

  /**
   * The emergency stop.
   *
   * @var \Drupal\useraccesshub\Logouts
   */
  private $logouts;

  /**
   * The largest body accepted, in bytes.
   */
  const MAX_BYTES = 262144;

  /**
   * The most changes one notification may carry.
   */
  const MAX_CHANGES = 1000;

  public function __construct(TokenVerifier $verifier, Connection $connection, ManagedRoles $managedRoles, Checks $checks, Accounts $accounts, Packages $packages, LoggerInterface $logger, Logouts $logouts) {
    $this->verifier = $verifier;
    $this->connection = $connection;
    $this->managedRoles = $managedRoles;
    $this->checks = $checks;
    $this->accounts = $accounts;
    $this->packages = $packages;
    $this->logger = $logger;
    $this->logouts = $logouts;
  }

  /**
   * {@inheritdoc}
   *
   * @return static
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('useraccesshub.token_verifier'),
      $container->get('useraccesshub.connection'),
      $container->get('useraccesshub.managed_roles'),
      $container->get('useraccesshub.checks'),
      $container->get('useraccesshub.accounts'),
      $container->get('useraccesshub.packages'),
      $container->get('logger.channel.useraccesshub'),
      $container->get('useraccesshub.logouts')
    );
  }

  /**
   * Verification: proves the hub reached this address (§3).
   */
  public function verify(Request $request): JsonResponse {
    return $this->handle($request, 'verify', function (array $body) use ($request): JsonResponse {
      $nonce = $body['nonce'] ?? NULL;
      if (!is_string($nonce) || $nonce === '' || strlen($nonce) > 64) {
        return $this->error(400, 'invalid_body', 'Send a nonce.');
      }
      $this->checks->recordMessage('verification', $request->getSchemeAndHttpHost());
      return new JsonResponse(['site' => $this->connection->siteId(), 'nonce' => $nonce]);
    });
  }

  /**
   * The managed roles (§8).
   */
  public function roles(Request $request): JsonResponse {
    return $this->handle($request, 'roles', function (): JsonResponse {
      $this->managedRoles->recordRead();
      $this->checks->recordMessage('roles request');
      return new JsonResponse(['roles' => $this->managedRoles->report()]);
    });
  }

  /**
   * Notifications: removals and role changes (§9).
   *
   * The body is {"changes": [...]}, each the person's whole state on the
   * site; one older than what's already applied is ignored.
   */
  public function notifications(Request $request): JsonResponse {
    return $this->handle($request, 'notify', function (array $body): JsonResponse {
      $changes = $body['changes'] ?? NULL;
      // A list: keys 0, 1, 2... in order (array_is_list() is PHP 8.1).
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
      return new JsonResponse(['received' => count($changes), 'applied' => $applied]);
    });
  }

  /**
   * An emergency stop: logs out everyone the hub logged in (§9).
   *
   * The body is {"before": <a time on the hub's clock>}.
   */
  public function logout(Request $request): JsonResponse {
    return $this->handle($request, 'logout', function (array $body, array $claims): JsonResponse {
      $ended = $this->logouts->apply($body['before'] ?? NULL, $claims['iat']);
      if ($ended === NULL) {
        return $this->error(400, 'invalid_body', 'Send before as a Unix time that has passed.');
      }
      $this->checks->recordMessage('logout');
      return new JsonResponse(['ended' => $ended]);
    });
  }

  /**
   * The package report (§10): core, modules and themes with versions.
   */
  public function packages(Request $request): JsonResponse {
    return $this->handle($request, 'packages', function (): JsonResponse {
      $this->checks->recordMessage('package report');
      return new JsonResponse([
        'platform' => 'drupal',
        'platform_version' => \Drupal::VERSION,
        'packages' => $this->packages->report(),
      ]);
    });
  }

  /**
   * Verifies the request, decodes the body and runs the endpoint.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $message
   *   The message: a key of TokenVerifier::TYPES.
   * @param callable(array<string, mixed>, array<string, mixed>): \Symfony\Component\HttpFoundation\JsonResponse $handler
   *   Runs with the body and the token's claims.
   */
  public function handle(Request $request, string $message, callable $handler): JsonResponse {
    if (strlen((string) $request->getContent()) > self::MAX_BYTES) {
      return $this->error(413, 'too_large', 'The body is too large.');
    }
    try {
      $claims = $this->verifier->verifyRequest($request, TokenVerifier::TYPES[$message]);
    }
    catch (InvalidToken $e) {
      if (in_array($e->reason, ['not_connected', 'wrong_site'], TRUE)) {
        return $this->error(409, 'not_connected', 'This site isn\'t connected to User Access Hub as that site.');
      }
      $this->logger->warning('Refused a @message request from the hub (@reason): @detail', [
        '@message' => $message,
        '@reason' => $e->reason,
        '@detail' => $e->getMessage(),
      ]);
      return $this->error(401, 'invalid_token', $e->reason);
    }
    // json_last_error(): JSON_THROW_ON_ERROR is PHP 7.3.
    $body = json_decode((string) $request->getContent(), TRUE, 32);
    if (json_last_error() !== JSON_ERROR_NONE) {
      return $this->error(400, 'invalid_body', 'The body isn\'t JSON.');
    }
    if (!is_array($body)) {
      return $this->error(400, 'invalid_body', 'The body must be a JSON object.');
    }
    return $handler($body, $claims);
  }

  /**
   * An error answer.
   */
  private function error(int $status, string $error, string $detail): JsonResponse {
    return new JsonResponse(['error' => $error, 'detail' => $detail], $status);
  }

}
