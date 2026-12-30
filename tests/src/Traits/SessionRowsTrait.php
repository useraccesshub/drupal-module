<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Traits;

use Drupal\useraccesshub\SignIn;

/**
 * Stored sessions, for kernel tests.
 */
trait SessionRowsTrait {

  /**
   * Makes the sessions table, as the site's first session does.
   */
  protected function installSessions(): void {
    $handler = $this->container->get('session_handler.storage');
    (new \ReflectionMethod($handler, 'ensureTableExists'))->invoke($handler);
  }

  /**
   * Stores a session, encoded as PHP does.
   *
   * @param string $sid
   *   The session ID.
   * @param int $uid
   *   The account.
   * @param array<string, mixed>|null $mark
   *   The hub's mark, if any.
   */
  protected function addSession(string $sid, int $uid, ?array $mark): void {
    $attributes = ['uid' => $uid] + ($mark === NULL ? [] : [SignIn::SESSION_KEY => $mark]) + ['other' => ['a' => 1]];
    $this->container->get('database')->insert('sessions')->fields([
      'sid' => $sid,
      'uid' => $uid,
      'hostname' => '192.0.2.1',
      'timestamp' => 1,
      'session' => '_sf2_attributes|' . serialize($attributes) . '_symfony_flashes|a:0:{}',
    ])->execute();
  }

  /**
   * The stored sessions' IDs, sorted.
   *
   * @return list<string>
   *   The IDs.
   */
  protected function sessionIds(): array {
    $ids = $this->container->get('database')->select('sessions', 's')->fields('s', ['sid'])->execute()->fetchCol();
    sort($ids);
    return $ids;
  }

}
