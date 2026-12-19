<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Session\SessionManagerInterface;
use Drupal\user\UserInterface;

/**
 * Logging in and out, and ending sessions.
 *
 * Core's functions: the services that replace them arrived in Drupal 11.4
 * and 11.5, after this line's cores.
 */
final class Sessions {

  /**
   * The session manager.
   *
   * @var \Drupal\Core\Session\SessionManagerInterface
   */
  private $sessionManager;

  /**
   * Builds the service.
   *
   * @param \Drupal\Core\Session\SessionManagerInterface $sessionManager
   *   The session manager.
   */
  public function __construct(SessionManagerInterface $sessionManager) {
    $this->sessionManager = $sessionManager;
  }

  /**
   * Ends every session of an account.
   */
  public function endAll(int $uid): void {
    $this->sessionManager->delete($uid);
  }

  /**
   * Logs an account in, in this request's session.
   */
  public function login(UserInterface $account): void {
    user_login_finalize($account);
  }

  /**
   * Logs the current account out.
   */
  public function logout(): void {
    user_logout();
  }

}
