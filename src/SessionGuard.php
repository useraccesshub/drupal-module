<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Linked accounts' sessions (sso-protocol.md §7).
 *
 * A linked account's session must come from the hub's sign-in, and ends
 * after the longest login session or at an emergency stop (see Logouts);
 * or from a one-time login link (break-glass), and ends after an hour.
 * Anything else is logged out.
 */
final class SessionGuard {

  /**
   * How long a break-glass session lasts, in seconds.
   */
  const BREAK_GLASS_LIFETIME = 3600;

  /**
   * The accounts.
   *
   * @var \Drupal\useraccesshub\Accounts
   */
  private $accounts;

  /**
   * The time.
   *
   * @var \Drupal\useraccesshub\ClockInterface
   */
  private $time;

  /**
   * The longest login session through the hub, in seconds.
   *
   * @var int
   */
  private $lifetime;

  /**
   * The emergency stop.
   *
   * @var \Drupal\useraccesshub\Logouts
   */
  private $logouts;

  /**
   * Builds the guard.
   */
  public function __construct(Accounts $accounts, ClockInterface $time, int $lifetime, Logouts $logouts) {
    $this->accounts = $accounts;
    $this->time = $time;
    $this->lifetime = $lifetime;
    $this->logouts = $logouts;
  }

  /**
   * What's wrong with an account's session, if anything.
   *
   * @param int $uid
   *   The account.
   * @param mixed $mark
   *   The session's mark from the hub's sign-in or break-glass.
   *
   * @return string|null
   *   ended, break_glass or not_hub; NULL if there's nothing wrong, or the
   *   account isn't linked.
   */
  public function problem(int $uid, $mark) {
    $sub = $uid > 0 ? $this->accounts->sub($uid) : NULL;
    if ($sub === NULL) {
      return NULL;
    }
    $now = $this->time->getCurrentTime();
    if (is_array($mark) && is_int($mark['sso'] ?? NULL) && ($mark['sub'] ?? NULL) === $sub) {
      return $now - $mark['sso'] > $this->lifetime || $this->logouts->covers($mark['iat'] ?? NULL) ? 'ended' : NULL;
    }
    if (is_array($mark) && is_int($mark['break_glass'] ?? NULL)) {
      return $now - $mark['break_glass'] > self::BREAK_GLASS_LIFETIME ? 'break_glass' : NULL;
    }
    return 'not_hub';
  }

  /**
   * Why a session was ended, for the login page.
   *
   * @param string $problem
   *   The reason: ended, break_glass or not_hub.
   *
   * @return string|null
   *   The message, or NULL if there's none.
   */
  public static function message(string $problem) {
    switch ($problem) {
      case 'ended':
        return t('Your login session ended. Log in with User Access Hub again.');

      case 'break_glass':
        return t('Your one-time login session ended after an hour.');

      case 'not_hub':
        return t('This account logs in through User Access Hub, so you were logged out. Use Log in with User Access Hub.');

      default:
        return NULL;
    }
  }

}
