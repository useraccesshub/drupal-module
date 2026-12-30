<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\useraccesshub\Jwt\TokenVerifier;

/**
 * The emergency stop: ends the sessions the hub made (sso-protocol.md §9).
 *
 * The hub sends a time on its own clock, in a signed message or in a login
 * token. Every session from a token issued at or before it ends, and so
 * does one that doesn't say. The latest time is kept: the session guard
 * and the sign-in check it, so a session this can't find (kept outside
 * the database, or saved again by a request that was already running) ends
 * at its next request, and a token from before it can't log anyone in.
 * Accounts, roles, local logins and break-glass sessions aren't touched.
 */
final class Logouts {

  /**
   * The variable with the latest time, on the hub's clock.
   */
  const SETTING = 'logged_out_before';

  /**
   * The settings.
   *
   * @var \Drupal\useraccesshub\Settings
   */
  private $settings;

  /**
   * Builds the service.
   */
  public function __construct(Settings $settings) {
    $this->settings = $settings;
  }

  /**
   * Whether a session or token was issued before everyone was logged out.
   *
   * @param mixed $issued
   *   The login token's iat, as kept with the session.
   */
  public function covers($issued): bool {
    $before = $this->before();
    return $before > 0 && (!is_int($issued) || $issued <= $before);
  }

  /**
   * Logs out everyone whose login token was issued at or before a time.
   *
   * @param mixed $before
   *   The time the hub sent.
   * @param int $issued
   *   When the hub signed the message or token that carried it. A later
   *   time is refused: it would keep people out until it passed.
   *
   * @return int|null
   *   How many sessions were ended now, or NULL if the time isn't valid.
   */
  public function apply($before, int $issued) {
    if (!is_int($before) || $before < 1 || $before > $issued + TokenVerifier::LEEWAY) {
      return NULL;
    }
    // Kept first, so a login finishing meanwhile is caught by the guard.
    $new = $before > $this->before();
    if ($new) {
      $this->settings->set(self::SETTING, $before);
    }
    $ended = $this->endSessions();
    if ($new || $ended > 0) {
      watchdog('useraccesshub', 'User Access Hub logged everyone out: logins through the hub were stopped. Sessions ended: @count.', ['@count' => $ended], WATCHDOG_WARNING);
    }
    return $ended;
  }

  /**
   * The latest time everyone was logged out, or 0.
   *
   * From the table on each check: variable_get() is cached.
   */
  private function before(): int {
    $value = db_query('SELECT value FROM {variable} WHERE name = :name', [
      ':name' => Settings::PREFIX . self::SETTING,
    ])->fetchField();
    $before = is_string($value) ? @unserialize($value, ['allowed_classes' => FALSE]) : 0;
    return is_int($before) ? $before : 0;
  }

  /**
   * Ends the linked accounts' sessions that are covered.
   *
   * @return int
   *   How many.
   */
  private function endSessions(): int {
    $ended = 0;
    $rows = db_query('SELECT s.sid, s.ssid, s.session FROM {sessions} s INNER JOIN {useraccesshub_account} a ON a.uid = s.uid')->fetchAll();
    foreach ($rows as $row) {
      $mark = self::mark($row->session);
      if (isset($mark['sso']) && $this->covers($mark['iat'] ?? NULL)) {
        $ended += (int) db_delete('sessions')->condition('sid', $row->sid)->condition('ssid', $row->ssid)->execute();
      }
    }
    return $ended;
  }

  /**
   * The hub's mark in a stored session, if any.
   *
   * @param mixed $session
   *   The session as PHP encoded it; PostgreSQL gives a stream.
   *
   * @return array<mixed>
   *   The mark: see SignIn::SESSION_KEY.
   */
  private static function mark($session): array {
    $session = is_resource($session) ? (string) stream_get_contents($session) : (string) $session;
    if (!preg_match('/(?:^|[;}])' . SignIn::SESSION_KEY . '\|(a:\d+:\{[^{}]*\})/', $session, $matches)) {
      return [];
    }
    $mark = @unserialize($matches[1], ['allowed_classes' => FALSE]);
    return is_array($mark) ? $mark : [];
  }

}
