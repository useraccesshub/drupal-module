<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Database\Connection as Database;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\useraccesshub\Jwt\TokenVerifier;
use Psr\Log\LoggerInterface;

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
   * The key/value collection, read on each check: state is cached.
   */
  public const COLLECTION = 'useraccesshub.logouts';

  /**
   * The latest time everyone was logged out, on the hub's clock.
   */
  private const KEY = 'before';

  /**
   * The database.
   *
   * @var \Drupal\Core\Database\Connection
   */
  private $database;

  /**
   * The key/value store.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  private $keyValue;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $logger;

  public function __construct(Database $database, KeyValueFactoryInterface $keyValue, LoggerInterface $logger) {
    $this->database = $database;
    $this->keyValue = $keyValue;
    $this->logger = $logger;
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
  public function apply($before, int $issued): ?int {
    if (!is_int($before) || $before < 1 || $before > $issued + TokenVerifier::LEEWAY) {
      return NULL;
    }
    // Kept first, so a login finishing meanwhile is caught by the guard.
    $new = $before > $this->before();
    if ($new) {
      $this->keyValue->get(self::COLLECTION)->set(self::KEY, $before);
    }
    $ended = $this->endSessions();
    if ($new || $ended > 0) {
      $this->logger->warning('User Access Hub logged everyone out: logins through the hub were stopped. Sessions ended: @count.', ['@count' => $ended]);
    }
    return $ended;
  }

  /**
   * Forgets the time, when the module is uninstalled.
   */
  public function forget(): void {
    $this->keyValue->get(self::COLLECTION)->deleteAll();
  }

  /**
   * The latest time everyone was logged out, or 0.
   */
  private function before(): int {
    $before = $this->keyValue->get(self::COLLECTION)->get(self::KEY);
    return is_int($before) ? $before : 0;
  }

  /**
   * Ends the linked accounts' sessions that are covered.
   *
   * @return int
   *   How many.
   */
  private function endSessions(): int {
    // Core makes the table with the first session.
    if (!$this->database->schema()->tableExists('sessions')) {
      return 0;
    }
    $query = $this->database->select('sessions', 's')->fields('s', ['sid', 'session']);
    $query->innerJoin(Accounts::TABLE, 'a', 'a.uid = s.uid');
    $sids = [];
    foreach ($query->execute() ?? [] as $row) {
      $mark = self::mark($row->session);
      if (isset($mark['sso']) && $this->covers($mark['iat'] ?? NULL)) {
        $sids[] = $row->sid;
      }
    }
    foreach (array_chunk($sids, 500) as $chunk) {
      $this->database->delete('sessions')->condition('sid', $chunk, 'IN')->execute();
    }
    return count($sids);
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
    $key = 's:' . strlen(SignIn::SESSION_KEY) . ':"' . SignIn::SESSION_KEY . '";';
    if (!preg_match('/' . $key . '(a:\d+:\{[^{}]*\})/', $session, $matches)) {
      return [];
    }
    $mark = @unserialize($matches[1], ['allowed_classes' => FALSE]);
    return is_array($mark) ? $mark : [];
  }

}
