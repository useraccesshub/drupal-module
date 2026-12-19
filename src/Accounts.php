<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Accounts linked to hub users (sso-protocol.md §7).
 *
 * The link table holds each linked account's hub user (sub), the version
 * of the last change applied to it, and whether the hub blocked it. The
 * version makes changes apply once and in order, whether they come in an
 * SSO token's changes, as the token's own state, or as a notification.
 */
final class Accounts {

  /**
   * The link table.
   */
  const TABLE = 'useraccesshub_account';

  /**
   * The managed roles.
   *
   * @var \Drupal\useraccesshub\ManagedRoles
   */
  private $managedRoles;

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
   * Builds the accounts.
   */
  public function __construct(ManagedRoles $managedRoles, Sessions $sessions, ClockInterface $time) {
    $this->managedRoles = $managedRoles;
    $this->sessions = $sessions;
    $this->time = $time;
  }

  /**
   * The account to sign in with a verified SSO token.
   *
   * Finds, converts or creates the account, refreshes its name and email,
   * and applies the token's state (roles, unblocking) unless a newer
   * change was already applied.
   *
   * @param array<string, mixed> $claims
   *   The token's claims.
   *
   * @return object
   *   The account.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  public function signIn(array $claims) {
    $sub = $claims['sub'] ?? NULL;
    $email = $claims['email'] ?? NULL;
    if (!is_string($sub) || !preg_match('/^uahu_[0-9a-z]{26}$/', $sub) || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      throw new SignInRefused('invalid', 'The hub sent an incomplete login.');
    }
    $name = is_string($claims['name'] ?? NULL) ? $claims['name'] : '';
    $version = is_int($claims['version'] ?? NULL) ? $claims['version'] : 0;
    $roles = is_array($claims['roles'] ?? NULL) ? $claims['roles'] : [];
    $account = $this->find($sub) ?: $this->convert($sub, $email) ?: $this->create($sub, $email, $name);
    $link = $this->link((int) $account->uid);
    if ($link === NULL) {
      throw new SignInRefused('invalid', 'The account could not be linked.');
    }
    if ($version >= $link['version']) {
      // The token is the newest state: apply it.
      $edit = $this->refresh($account, $email, $name) + ['roles' => $this->roles($account, $roles)];
      if (!$account->status && $link['blocked']) {
        $edit['status'] = 1;
        watchdog('useraccesshub', 'Unblocked @name (uid @uid): they were given access again in User Access Hub.', [
          '@name' => $account->name,
          '@uid' => $account->uid,
        ], WATCHDOG_NOTICE);
      }
      $account = $this->save($account, $edit);
      $this->record((int) $account->uid, $version, FALSE);
    }
    elseif ($link['blocked']) {
      throw new SignInRefused('removed', 'Your access to this site was removed in User Access Hub.');
    }
    if (!$account->status) {
      throw new SignInRefused('blocked', 'Your account on this site is blocked. Ask a site administrator.');
    }
    return $account;
  }

  /**
   * Applies a change: from a token's changes or a notification.
   *
   * @param array<string, mixed> $change
   *   The person's state: sub, version, and roles or blocked: TRUE.
   *
   * @return bool
   *   Whether it was applied; FALSE if it's older than what's applied, for
   *   nobody linked here, or malformed.
   */
  public function applyChange(array $change): bool {
    $sub = $change['sub'] ?? NULL;
    $version = $change['version'] ?? NULL;
    if (!is_string($sub) || !is_int($version)) {
      return FALSE;
    }
    $account = $this->find($sub);
    $link = $account === NULL ? NULL : $this->link((int) $account->uid);
    if ($account === NULL || $link === NULL || $version <= $link['version']) {
      return FALSE;
    }
    if (($change['blocked'] ?? FALSE) === TRUE) {
      $this->block($account);
      $this->record((int) $account->uid, $version, TRUE);
      return TRUE;
    }
    if (!is_array($change['roles'] ?? NULL)) {
      return FALSE;
    }
    $this->save($account, ['roles' => $this->roles($account, $change['roles'])]);
    // Access given again: the next login unblocks; until then, stay out.
    $this->record((int) $account->uid, $version, !$account->status && $link['blocked']);
    return TRUE;
  }

  /**
   * The account linked to a hub user, if any.
   *
   * @return object|null
   *   The account, or NULL if none is linked.
   */
  public function find(string $sub) {
    $uid = db_query('SELECT uid FROM {' . self::TABLE . '} WHERE sub = :sub', [':sub' => $sub])->fetchField();
    if ($uid === FALSE) {
      return NULL;
    }
    $account = user_load((int) $uid, TRUE);
    return is_object($account) ? $account : NULL;
  }

  /**
   * The hub user an account is linked to, if any.
   *
   * @return string|null
   *   The hub user's ID, or NULL if the account isn't linked.
   */
  public function sub(int $uid) {
    $link = $this->link($uid);
    return $link === NULL ? NULL : $link['sub'];
  }

  /**
   * An account's link, for the account form: hub ID, when linked, blocked.
   *
   * @return array{sub: string, linked: int, blocked: bool}|null
   *   NULL when the account isn't linked.
   */
  public function details(int $uid) {
    $link = $this->link($uid);
    return $link === NULL ? NULL : ['sub' => $link['sub'], 'linked' => $link['linked'], 'blocked' => $link['blocked']];
  }

  /**
   * Whether the hub blocked an account.
   */
  public function isBlockedByHub(int $uid): bool {
    return $this->link($uid)['blocked'] ?? FALSE;
  }

  /**
   * Every linked account: whether the hub blocked it, by uid.
   *
   * @return array<int, bool>
   *   Blocked by the hub, by uid.
   */
  public function all(): array {
    $all = [];
    foreach (db_query('SELECT uid, blocked FROM {' . self::TABLE . '} ORDER BY uid') as $row) {
      $all[(int) $row->uid] = (bool) $row->blocked;
    }
    return $all;
  }

  /**
   * Removes every link, as when disconnecting.
   */
  public function unlinkAll() {
    db_delete(self::TABLE)->execute();
  }

  /**
   * Removes an account's link, as when the account is deleted.
   */
  public function unlink(int $uid) {
    db_delete(self::TABLE)->condition('uid', $uid)->execute();
  }

  /**
   * The link row for an account.
   *
   * @return array{uid: int, sub: string, version: int, blocked: bool, linked: int}|null
   *   The link.
   */
  private function link(int $uid) {
    $row = db_query('SELECT uid, sub, version, blocked, linked FROM {' . self::TABLE . '} WHERE uid = :uid', [':uid' => $uid])->fetchAssoc();
    if (!is_array($row)) {
      return NULL;
    }
    return [
      'uid' => (int) $row['uid'],
      'sub' => (string) $row['sub'],
      'version' => (int) $row['version'],
      'blocked' => (bool) $row['blocked'],
      'linked' => (int) $row['linked'],
    ];
  }

  /**
   * Converts the unlinked account with this email, if there is one.
   *
   * @return object|null
   *   The account, or NULL if there's none to convert.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  private function convert(string $sub, string $email) {
    $uid = db_query('SELECT uid FROM {users} WHERE LOWER(mail) = LOWER(:mail) AND uid > 0 ORDER BY uid', [':mail' => $email])->fetchField();
    if ($uid === FALSE) {
      return NULL;
    }
    if ($this->link((int) $uid) !== NULL) {
      throw new SignInRefused('conflict', 'An account here with your email address is linked to another User Access Hub account. Ask a site administrator.');
    }
    if (!$this->insertLink((int) $uid, $sub)) {
      return $this->find($sub);
    }
    // Linked accounts never log in locally: forget the password and end
    // every session that existed before.
    $account = $this->save(user_load((int) $uid, TRUE), ['pass' => user_password(32)]);
    $this->sessions->endAll((int) $uid);
    watchdog('useraccesshub', 'Converted @name (uid @uid) to an account linked to User Access Hub user @sub.', [
      '@name' => $account->name,
      '@uid' => $uid,
      '@sub' => $sub,
    ], WATCHDOG_NOTICE);
    return $account;
  }

  /**
   * Creates an account for a hub user's first login.
   *
   * @return object
   *   The account.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  private function create(string $sub, string $email, string $name) {
    $new = (object) ['is_new' => TRUE];
    $account = $this->save($new, [
      'name' => $this->uniqueName($name !== '' ? $name : strstr($email, '@', TRUE)),
      'mail' => $email,
      'init' => $email,
      'pass' => user_password(32),
      'status' => 1,
    ]);
    if (!$this->insertLink((int) $account->uid, $sub)) {
      // Another request linked this hub user meanwhile: use that account.
      user_delete((int) $account->uid);
      $found = $this->find($sub);
      if ($found === NULL) {
        throw new SignInRefused('invalid', 'The account could not be linked.');
      }
      return $found;
    }
    watchdog('useraccesshub', 'Created @name (uid @uid) for User Access Hub user @sub.', [
      '@name' => $account->name,
      '@uid' => $account->uid,
      '@sub' => $sub,
    ], WATCHDOG_NOTICE);
    return $account;
  }

  /**
   * Inserts a link; FALSE if the sub or the account is already linked.
   */
  private function insertLink(int $uid, string $sub): bool {
    try {
      db_insert(self::TABLE)->fields([
        'uid' => $uid,
        'sub' => $sub,
        'version' => 0,
        'blocked' => 0,
        'linked' => $this->time->getCurrentTime(),
      ])->execute();
      return TRUE;
    }
    catch (\PDOException $e) {
      return FALSE;
    }
  }

  /**
   * Records the change version applied and whether the hub blocked.
   */
  private function record(int $uid, int $version, bool $blocked) {
    db_update(self::TABLE)
      ->fields(['version' => $version, 'blocked' => (int) $blocked])
      ->condition('uid', $uid)->execute();
  }

  /**
   * Saves an account, and gives back the saved one.
   *
   * @param object $account
   *   The account.
   * @param array<string, mixed> $edit
   *   What to change.
   *
   * @return object
   *   The account as saved.
   *
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  private function save($account, array $edit) {
    $saved = user_save($account, $edit);
    if (!is_object($saved)) {
      throw new SignInRefused('invalid', 'The account could not be saved.');
    }
    return $saved;
  }

  /**
   * What to refresh from the hub: email and name, where nobody else has them.
   *
   * @return array<string, string>
   *   The changes for user_save().
   */
  private function refresh($account, string $email, string $name): array {
    $edit = [];
    if (drupal_strtolower((string) $account->mail) !== drupal_strtolower($email)) {
      if (!$this->taken('mail', $email, (int) $account->uid)) {
        $edit['mail'] = $email;
      }
      else {
        watchdog('useraccesshub', 'Kept the email of @name: @email is used by another account.', [
          '@name' => $account->name,
          '@email' => $email,
        ], WATCHDOG_WARNING);
      }
    }
    $wanted = $this->cleanName($name);
    if ($wanted !== '' && $wanted !== $account->name && !$this->taken('name', $wanted, (int) $account->uid)) {
      $edit['name'] = $wanted;
    }
    return $edit;
  }

  /**
   * The account's roles with the managed ones set as the hub gives them.
   *
   * @param object $account
   *   The account.
   * @param array<mixed> $roles
   *   The roles the hub gives; any that isn't managed is dropped. Other
   *   roles are kept.
   *
   * @return array<int, string>
   *   Role names, by role ID, for user_save().
   */
  private function roles($account, array $roles): array {
    $given = $this->managedRoles->filter($roles);
    $available = $this->managedRoles->available();
    $result = is_array($account->roles ?? NULL) ? $account->roles : [];
    foreach ($this->managedRoles->ids() as $rid) {
      if (in_array($rid, $given, TRUE)) {
        $result[(int) $rid] = $available[$rid];
      }
      else {
        unset($result[(int) $rid]);
      }
    }
    return $result;
  }

  /**
   * Blocks an account the hub removed, and ends its sessions.
   */
  private function block($account) {
    if ($account->status) {
      $this->save($account, ['status' => 0]);
    }
    $this->sessions->endAll((int) $account->uid);
    watchdog('useraccesshub', 'Blocked @name (uid @uid): their access was removed in User Access Hub.', [
      '@name' => $account->name,
      '@uid' => $account->uid,
    ], WATCHDOG_NOTICE);
  }

  /**
   * Whether another account has this name or email.
   */
  private function taken(string $field, string $value, int $uid): bool {
    $column = $field === 'mail' ? 'mail' : 'name';
    return (bool) db_query("SELECT 1 FROM {users} WHERE LOWER($column) = LOWER(:value) AND uid <> :uid", [
      ':value' => $value,
      ':uid' => $uid,
    ])->fetchField();
  }

  /**
   * A valid username from the hub's display name, or ''.
   */
  private function cleanName(string $name): string {
    // The characters Drupal allows in usernames; anything else is a space.
    $name = trim((string) preg_replace('/[^\x{C0}-\x{F7} a-z0-9@+_.\'-]/iu', ' ', $name));
    $name = (string) preg_replace('/ {2,}/', ' ', $name);
    return trim(drupal_substr($name, 0, USERNAME_MAX_LENGTH - 4));
  }

  /**
   * A username nobody has, from a display name or email.
   */
  private function uniqueName(string $name): string {
    $base = $this->cleanName($name);
    $base = $base !== '' ? $base : 'user';
    for ($i = 1; $i < 1000; $i++) {
      $candidate = $i === 1 ? $base : "$base $i";
      if (!$this->taken('name', $candidate, 0)) {
        return $candidate;
      }
    }
    return $base . ' ' . bin2hex(random_bytes(3));
  }

}
