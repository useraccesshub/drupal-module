<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\useraccesshub\Connect\Connector;

/**
 * Disconnecting from the hub (sso-protocol.md §11, §15).
 *
 * The site ID and everything the hub told the site go; the managed roles
 * and login settings stay, in case it connects again. The accounts linked
 * to the hub are kept as normal accounts, blocked or deleted, as chosen;
 * the current account and uid 1 are always kept.
 */
final class Disconnect {

  /**
   * What can happen to the linked accounts.
   */
  const ACCOUNTS = ['keep', 'block', 'delete'];

  /**
   * The settings the hub told the site, and the connection's own state.
   */
  const FORGET = [
    'site_id',
    'origins',
    Connector::STARTED,
    Connector::STATE_PENDING,
    Connector::STATE_CONNECTED,
    Checks::STATE_RAN,
    Checks::STATE_LAST_MESSAGE,
    Checks::STATE_VERIFIED,
    ManagedRoles::STATE_READ,
    KeySet::STATE_RETRY,
  ];

  /**
   * The settings.
   *
   * @var \Drupal\useraccesshub\Settings
   */
  private $settings;

  /**
   * The accounts.
   *
   * @var \Drupal\useraccesshub\Accounts
   */
  private $accounts;

  /**
   * The sessions.
   *
   * @var \Drupal\useraccesshub\Sessions
   */
  private $sessions;

  /**
   * Builds the service.
   */
  public function __construct(Settings $settings, Accounts $accounts, Sessions $sessions) {
    $this->settings = $settings;
    $this->accounts = $accounts;
    $this->sessions = $sessions;
  }

  /**
   * The linked accounts, for the question: names by uid.
   *
   * @return array{active: array<int, string>, blocked: array<int, string>, spared: array<int, string>}
   *   Active and hub-blocked accounts, and those never blocked or deleted
   *   (the current user, uid 1), which are also among the others.
   */
  public function linked(): array {
    $all = $this->accounts->all();
    $linked = ['active' => [], 'blocked' => [], 'spared' => []];
    foreach (user_load_multiple(array_keys($all)) as $uid => $account) {
      $uid = (int) $uid;
      $linked[$all[$uid] ? 'blocked' : 'active'][$uid] = (string) $account->name;
      if ($this->spared($uid)) {
        $linked['spared'][$uid] = (string) $account->name;
      }
    }
    return $linked;
  }

  /**
   * Disconnects.
   *
   * @param string $accounts
   *   One of ACCOUNTS.
   *
   * @return int[]
   *   The accounts to delete, for the caller to run as a batch with
   *   user_cancel() (deleting is never done here, so it can't time out).
   */
  public function disconnect(string $accounts): array {
    if (!in_array($accounts, self::ACCOUNTS, TRUE)) {
      throw new \InvalidArgumentException("Choose keep, block or delete, not $accounts.");
    }
    $linked = $this->linked();
    $this->forget();
    $this->accounts->unlinkAll();
    $blocked = [];
    $delete = [];
    if ($accounts === 'block') {
      foreach (array_diff_key($linked['active'], $linked['spared']) as $uid => $name) {
        $account = user_load($uid, TRUE);
        if (is_object($account) && $account->status) {
          user_save($account, ['status' => 0]);
          $this->sessions->endAll($uid);
          $blocked[] = $name;
        }
      }
    }
    elseif ($accounts === 'delete') {
      $delete = array_keys(array_diff_key($linked['active'] + $linked['blocked'], $linked['spared']));
    }
    $what = [
      'keep' => 'kept as normal accounts',
      'block' => 'blocked ' . (implode(', ', $blocked) ?: 'none'),
      'delete' => count($delete) . ' to be deleted, their content attributed to Anonymous',
    ];
    watchdog('useraccesshub', 'Disconnected from User Access Hub. Linked accounts: @count, @what.', [
      '@count' => count($linked['active']) + count($linked['blocked']),
      '@what' => $what[$accounts],
    ], WATCHDOG_WARNING);
    return $delete;
  }

  /**
   * The command line's uah-disconnect.
   *
   * @param string $accounts
   *   One of ACCOUNTS.
   * @param callable $confirm
   *   Asks to confirm: takes the question, gives a bool.
   * @param callable $say
   *   Prints a line.
   *
   * @return bool
   *   Whether it disconnected.
   */
  public function command(string $accounts, callable $confirm, callable $say): bool {
    if (!in_array($accounts, self::ACCOUNTS, TRUE)) {
      throw new \InvalidArgumentException('--accounts is keep, block or delete.');
    }
    if ($this->settings->string('site_id') === '') {
      $say("This site isn't connected to User Access Hub.");
      return FALSE;
    }
    $linked = $this->linked();
    $say(sprintf('Accounts linked to the hub: %d (%s).', count($linked['active']), implode(', ', $linked['active']) ?: 'none'));
    if ($linked['blocked'] !== []) {
      $say(sprintf('Blocked by the hub, %s: %s.', $accounts === 'delete' ? 'deleted too' : 'staying blocked', implode(', ', $linked['blocked'])));
    }
    if ($accounts !== 'keep' && $linked['spared'] !== []) {
      $say(sprintf('Kept as normal accounts whatever you choose: %s.', implode(', ', $linked['spared'])));
    }
    $what = [
      'keep' => 'keep them as normal accounts',
      'block' => 'block them',
      'delete' => 'delete them, their content attributed to Anonymous',
    ][$accounts];
    if (!$confirm("Disconnect from User Access Hub and $what?")) {
      return FALSE;
    }
    $this->queueDelete($this->disconnect($accounts));
    $this->processNow();
    $say('Disconnected from User Access Hub.');
    return TRUE;
  }

  /**
   * Queues deleting accounts, their content attributed to Anonymous.
   *
   * As Drupal's own cancellation, a batch: a form runs it after submitting;
   * the command line calls processNow().
   *
   * @param int[] $uids
   *   The accounts.
   */
  public function queueDelete(array $uids) {
    foreach ($uids as $uid) {
      user_cancel([], $uid, 'user_cancel_reassign');
    }
  }

  /**
   * Runs the queued batch in this process, for the command line.
   */
  public function processNow() {
    $batch = &batch_get();
    if (!$batch) {
      return;
    }
    if (function_exists('drush_backend_batch_process')) {
      drush_backend_batch_process();
      return;
    }
    $batch['progressive'] = FALSE;
    batch_process();
  }

  /**
   * Removes the site ID and everything the hub told the site.
   *
   * Managed roles and login settings stay, in case it connects again.
   */
  public function forget() {
    $this->settings->delete(self::FORGET);
    db_delete(SignIn::TABLE)->execute();
    cache_clear_all(KeySet::CID, KeySet::BIN);
    drupal_static_reset('useraccesshub_service');
  }

  /**
   * Whether an account is never blocked or deleted here.
   */
  private function spared(int $uid): bool {
    return $uid === 1 || $uid === (int) $GLOBALS['user']->uid;
  }

}
