<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\EventSubscriber;

use Drupal\useraccesshub\ClockInterface;
use Drupal\useraccesshub\Logouts;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\Sessions;
use Drupal\useraccesshub\SignIn;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\GetResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Accounts linked to the hub only use sessions the hub made (§7, A8).
 *
 * Checked on every request, after authentication and its route filter: a
 * linked account must be in a session marked by the hub's sign-in (within
 * the Login tab's longest session) or by break-glass (within an hour).
 * A hub session from before an emergency stop is over too (see Logouts).
 * Anything else, such as a session from before the account was linked or
 * one made by another login module, is logged out. Session-less logins
 * (Basic Auth, tokens) are refused for linked accounts.
 *
 * The login page says why, from ?useraccesshub= (see message()): a
 * message in the session would be lost with the session the logout ends.
 */
final class SessionGuard implements EventSubscriberInterface {

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  private $currentUser;

  /**
   * The accounts.
   *
   * @var \Drupal\useraccesshub\Accounts
   */
  private $accounts;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  private $configFactory;

  /**
   * The sessions.
   *
   * @var \Drupal\useraccesshub\Sessions
   */
  private $sessions;

  /**
   * The time.
   *
   * @var \Drupal\useraccesshub\ClockInterface
   */
  private $time;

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

  use StringTranslationTrait;

  /**
   * How long a break-glass session lasts, in seconds.
   */
  const BREAK_GLASS_LIFETIME = 3600;

  /**
   * Routes that log in by one-time link: break-glass is marked there.
   */
  const RESET_ROUTES = ['user.reset', 'user.reset.form', 'user.reset.login'];

  /**
   * Routes that start or finish a hub login: a stale session just ends.
   */
  const SIGN_IN_ROUTES = ['useraccesshub.sso_start', 'useraccesshub.sso', 'user.logout', 'user.logout.confirm'];

  public function __construct(AccountProxyInterface $currentUser, Accounts $accounts, ConfigFactoryInterface $configFactory, Sessions $sessions, ClockInterface $time, LoggerInterface $logger, Logouts $logouts) {
    $this->currentUser = $currentUser;
    $this->accounts = $accounts;
    $this->configFactory = $configFactory;
    $this->sessions = $sessions;
    $this->time = $time;
    $this->logger = $logger;
    $this->logouts = $logouts;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The events, with their methods.
   */
  public static function getSubscribedEvents(): array {
    // After AuthenticationSubscriber::onKernelRequestFilterProvider (31).
    return [KernelEvents::REQUEST => ['onRequest', 30]];
  }

  /**
   * Checks a linked account's session.
   */
  public function onRequest(GetResponseEvent $event) {
    // GetResponseEvent: Drupal 8's Symfony 3.4 has no RequestEvent, and
    // Drupal 9's passes one (a subclass).
    if (!$event->isMasterRequest() || $this->currentUser->isAnonymous()) {
      return;
    }
    $uid = (int) $this->currentUser->id();
    $sub = $this->accounts->sub($uid);
    $request = $event->getRequest();
    $route = $request->attributes->get('_route');
    if ($sub === NULL || in_array($route, self::RESET_ROUTES, TRUE)) {
      return;
    }

    $session = $request->hasSession() ? $request->getSession() : NULL;
    if ($session === NULL || (int) $session->get('uid') !== $uid) {
      $this->logger->warning('Refused a login without a session for @name, which is linked to User Access Hub.', [
        '@name' => $this->currentUser->getAccountName(),
      ]);
      $message = (string) $this->t('Accounts linked to User Access Hub can only log in through the hub.');
      $event->setResponse(new Response($message, 403, ['Content-Type' => 'text/plain; charset=utf-8']));
      return;
    }

    $problem = $this->problem($session->get(SignIn::SESSION_KEY), $sub);
    if ($problem === NULL) {
      return;
    }
    $this->logger->notice('Logged out @name: @problem', [
      '@name' => $this->currentUser->getAccountName(),
      '@problem' => (string) self::message($problem),
    ]);
    $this->sessions->logout();
    if (in_array($route, self::SIGN_IN_ROUTES, TRUE)) {
      return;
    }
    $query = ['useraccesshub' => $problem];
    if ($request->isMethod('GET')) {
      $query['destination'] = $request->getRequestUri();
    }
    $event->setResponse(new RedirectResponse(Url::fromRoute('user.login', [], ['query' => $query])->toString()));
  }

  /**
   * Why a session was ended, for the login page.
   *
   * @param string $problem
   *   The reason: ended, break_glass or not_hub.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The message, or NULL if there's none.
   */
  public static function message(string $problem) {
    switch ($problem) {
      case 'ended':
        return new TranslatableMarkup('Your login session ended. Log in with User Access Hub again.');

      case 'break_glass':
        return new TranslatableMarkup('Your one-time login session ended after an hour.');

      case 'not_hub':
        return new TranslatableMarkup('This account logs in through User Access Hub, so you were logged out. Use Log in with User Access Hub.');

      default:
        return NULL;
    }
  }

  /**
   * What's wrong with a linked account's session, if anything.
   *
   * @param mixed $mark
   *   The session's mark from the hub's sign-in or break-glass.
   * @param string $sub
   *   The account's hub user.
   *
   * @return string|null
   *   The problem, or NULL if there's none.
   */
  private function problem($mark, string $sub) {
    $now = $this->time->getCurrentTime();
    if (is_array($mark) && is_int($mark['sso'] ?? NULL) && ($mark['sub'] ?? NULL) === $sub) {
      $lifetime = $this->configFactory->get('useraccesshub.settings')->get('session_lifetime');
      $lifetime = is_int($lifetime) && $lifetime > 0 ? $lifetime : 43200;
      return $now - $mark['sso'] > $lifetime || $this->logouts->covers($mark['iat'] ?? NULL) ? 'ended' : NULL;
    }
    if (is_array($mark) && is_int($mark['break_glass'] ?? NULL)) {
      return $now - $mark['break_glass'] > self::BREAK_GLASS_LIFETIME ? 'break_glass' : NULL;
    }
    return 'not_hub';
  }

}
