<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Session\SessionManagerInterface;

/**
 * Ends every session of an account, on any supported core.
 *
 * Drupal 11.4 added UserSessionRepositoryInterface::deleteAll() and
 * deprecated SessionManagerInterface::delete(); Drupal 12 removed it.
 */
final class Sessions {

  /**
   * Builds the service.
   *
   * @param \Drupal\Core\Session\SessionManagerInterface $sessionManager
   *   The session manager.
   * @param object|null $repository
   *   Core's UserSessionRepositoryInterface, on Drupal 11.4 and later.
   */
  public function __construct(
    private readonly SessionManagerInterface $sessionManager,
    private readonly ?object $repository = NULL,
  ) {}

  /**
   * Ends every session of an account.
   */
  public function endAll(int $uid): void {
    if ($this->repository !== NULL && method_exists($this->repository, 'deleteAll')) {
      $this->repository->deleteAll($uid);
      return;
    }
    // @phpstan-ignore method.deprecated (Drupal 11.0 to 11.3 have no repository.)
    $this->sessionManager->delete($uid);
  }

}
