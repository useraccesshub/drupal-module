<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Logging in and out, and ending an account's sessions.
 */
final class Sessions {

  /**
   * Ends every session of an account.
   */
  public function endAll(int $uid) {
    // Not drupal_session_destroy_uid(), which does nothing while sessions
    // aren't saved, as during cron.
    db_delete('sessions')->condition('uid', $uid)->execute();
  }

  /**
   * Logs an account in, in this request's session.
   *
   * @param object $account
   *   The account.
   */
  public function login($account) {
    // Loaded afresh: a just-saved account lacks what loading adds.
    $GLOBALS['user'] = user_load((int) $account->uid, TRUE);
    user_login_finalize();
  }

  /**
   * Logs the current account out, as user_logout() does, without leaving.
   */
  public function logout() {
    global $user;
    watchdog('user', 'Session closed for %name.', ['%name' => $user->name]);
    module_invoke_all('user_logout', $user);
    // Destroying the session makes the current user anonymous.
    if (drupal_session_started()) {
      session_destroy();
    }
    $user = drupal_anonymous_user();
  }

}
