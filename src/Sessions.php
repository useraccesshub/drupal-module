<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Session\SessionManagerInterface;
use Drupal\user\UserInterface;

/**
 * Logging in and out, and ending sessions, on any supported core.
 *
 * Drupal 11.4 added UserSessionRepositoryInterface::deleteAll() and
 * deprecated SessionManagerInterface::delete(), which Drupal 12 removed.
 * Drupal 11.5 added the LoginFinalizer and LogoutFinalizer services and
 * deprecated user_login_finalize() and user_logout().
 */
final class Sessions {

  /**
   * The session manager.
   *
   * @var \Drupal\Core\Session\SessionManagerInterface
   */
  private $sessionManager;

  /**
   * The repository.
   *
   * @var object|null
   */
  private $repository;

  /**
   * The login finalizer.
   *
   * @var object|null
   */
  private $loginFinalizer;

  /**
   * The logout finalizer.
   *
   * @var object|null
   */
  private $logoutFinalizer;

  /**
   * Builds the service.
   *
   * @param \Drupal\Core\Session\SessionManagerInterface $sessionManager
   *   The session manager.
   * @param object|null $repository
   *   Core's UserSessionRepositoryInterface, from Drupal 11.4.
   * @param object|null $loginFinalizer
   *   Core's LoginFinalizer, from Drupal 11.5.
   * @param object|null $logoutFinalizer
   *   Core's LogoutFinalizer, from Drupal 11.5.
   */
  public function __construct(SessionManagerInterface $sessionManager, ?object $repository = NULL, ?object $loginFinalizer = NULL, ?object $logoutFinalizer = NULL) {
    $this->sessionManager = $sessionManager;
    $this->repository = $repository;
    $this->loginFinalizer = $loginFinalizer;
    $this->logoutFinalizer = $logoutFinalizer;
  }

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

  /**
   * Logs an account in, in this request's session.
   */
  public function login(UserInterface $account): void {
    if ($this->loginFinalizer !== NULL && method_exists($this->loginFinalizer, 'finalizeLogin')) {
      $this->loginFinalizer->finalizeLogin($account);
      return;
    }
    // @phpstan-ignore function.deprecated (Drupal 11.0 to 11.4 have no finalizer.)
    user_login_finalize($account);
  }

  /**
   * Logs the current account out.
   */
  public function logout(): void {
    if ($this->logoutFinalizer !== NULL && method_exists($this->logoutFinalizer, 'finalizeLogout')) {
      $this->logoutFinalizer->finalizeLogout();
      return;
    }
    // @phpstan-ignore function.deprecated (Drupal 11.0 to 11.4 have no finalizer.)
    user_logout();
  }

}
