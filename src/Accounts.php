<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\Connection as Database;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;

/**
 * Accounts linked to the hub (sso-protocol.md §7, §9).
 *
 * The module's own table links each account to one hub user (sub), with
 * the last change version applied and whether the hub blocked it. An
 * account is found by sub, else an unlinked account with the same email
 * is converted (uid 1 too), else one is created. Changes, from tokens or
 * notifications, are the person's whole state on the site and apply only
 * if newer than the last one applied.
 */
final class Accounts {

  /**
   * Core's longest username.
   *
   * UserInterface::USERNAME_MAX_LENGTH from Drupal 8.3, the global
   * USERNAME_MAX_LENGTH before it.
   */
  const USERNAME_MAX_LENGTH = 60;

  /**
   * The database.
   *
   * @var \Drupal\Core\Database\Connection
   */
  private $database;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  private $entityTypeManager;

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
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $logger;

  /**
   * The link table.
   */
  const TABLE = 'useraccesshub_account';

  public function __construct(Database $database, EntityTypeManagerInterface $entityTypeManager, ManagedRoles $managedRoles, Sessions $sessions, ClockInterface $time, LoggerInterface $logger) {
    $this->database = $database;
    $this->entityTypeManager = $entityTypeManager;
    $this->managedRoles = $managedRoles;
    $this->sessions = $sessions;
    $this->time = $time;
    $this->logger = $logger;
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
   * @throws \Drupal\useraccesshub\SignInRefused
   */
  public function signIn(array $claims): UserInterface {
    $sub = $claims['sub'] ?? NULL;
    $email = $claims['email'] ?? NULL;
    if (!is_string($sub) || !preg_match('/^uahu_[0-9a-z]{26}$/', $sub) || !is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
      throw new SignInRefused('invalid', 'The hub sent an incomplete login.');
    }
    $name = is_string($claims['name'] ?? NULL) ? $claims['name'] : '';
    $version = is_int($claims['version'] ?? NULL) ? $claims['version'] : 0;
    $roles = is_array($claims['roles'] ?? NULL) ? $claims['roles'] : [];

    $account = $this->find($sub) ?? $this->convert($sub, $email) ?? $this->create($sub, $email, $name);
    $link = $this->link((int) $account->id());
    if ($link === NULL) {
      throw new SignInRefused('invalid', 'The account could not be linked.');
    }

    if ($version >= $link['version']) {
      // The token is the newest state: apply it.
      $this->refresh($account, $email, $name);
      $this->setRoles($account, $roles);
      if (!$account->isActive() && $link['blocked']) {
        $account->activate();
        $this->logger->notice('Unblocked @name (uid @uid): they were given access again in User Access Hub.', [
          '@name' => $account->getAccountName(),
          '@uid' => $account->id(),
        ]);
      }
      $account->save();
      $this->record((int) $account->id(), $version, FALSE);
    }
    elseif ($link['blocked']) {
      throw new SignInRefused('removed', 'Your access to this site was removed in User Access Hub.');
    }
    if (!$account->isActive()) {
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
    $link = $account === NULL ? NULL : $this->link((int) $account->id());
    if ($account === NULL || $link === NULL || $version <= $link['version']) {
      return FALSE;
    }
    if (($change['blocked'] ?? FALSE) === TRUE) {
      $this->block($account);
      $this->record((int) $account->id(), $version, TRUE);
      return TRUE;
    }
    if (!is_array($change['roles'] ?? NULL)) {
      return FALSE;
    }
    $this->setRoles($account, $change['roles']);
    if (!$account->isActive() && $link['blocked']) {
      // Access given again: the next login unblocks; until then, stay out.
      $this->record((int) $account->id(), $version, TRUE);
      $account->save();
      return TRUE;
    }
    $account->save();
    $this->record((int) $account->id(), $version, FALSE);
    return TRUE;
  }

  /**
   * The account linked to a hub user, if any.
   *
   * @return \Drupal\user\UserInterface|null
   *   The account, or NULL if none is linked.
   */
  public function find(string $sub) {
    $result = $this->database->select(self::TABLE, 'a')->fields('a', ['uid'])
      ->condition('sub', $sub)->execute();
    $uid = $result ? $result->fetchField() : NULL;
    if ($uid === FALSE || $uid === NULL) {
      return NULL;
    }
    $account = $this->entityTypeManager->getStorage('user')->load($uid);
    return $account instanceof UserInterface ? $account : NULL;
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
    $rows = $this->database->select(self::TABLE, 'a')->fields('a', ['uid', 'blocked'])->orderBy('uid')->execute();
    $all = [];
    foreach ($rows ?? [] as $row) {
      $all[(int) $row->uid] = (bool) $row->blocked;
    }
    return $all;
  }

  /**
   * Removes every link, as when disconnecting.
   */
  public function unlinkAll() {
    $this->database->delete(self::TABLE)->execute();
  }

  /**
   * Removes an account's link, as when the account is deleted.
   */
  public function unlink(int $uid) {
    $this->database->delete(self::TABLE)->condition('uid', $uid)->execute();
  }

  /**
   * The link row for an account.
   *
   * @return array{uid: int, sub: string, version: int, blocked: bool, linked: int}|null
   *   The link.
   */
  private function link(int $uid) {
    $result = $this->database->select(self::TABLE, 'a')
      ->fields('a', ['uid', 'sub', 'version', 'blocked', 'linked'])
      ->condition('uid', $uid)->execute();
    $row = $result ? $result->fetchAssoc() : NULL;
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
   * @return \Drupal\user\UserInterface|null
   *   The account, or NULL if it could not be linked.
   */
  private function convert(string $sub, string $email) {
    $found = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $email]);
    $account = reset($found);
    if (!$account instanceof UserInterface || $account->isAnonymous()) {
      return NULL;
    }
    if ($this->link((int) $account->id()) !== NULL) {
      throw new SignInRefused('conflict', 'An account here with your email address is linked to another User Access Hub account. Ask a site administrator.');
    }
    if (!$this->insertLink((int) $account->id(), $sub)) {
      return $this->find($sub);
    }
    // Linked accounts never log in locally: forget the password and end
    // every session that existed before.
    $account->setPassword(Crypt::randomBytesBase64(32));
    $account->save();
    $this->sessions->endAll((int) $account->id());
    $this->logger->notice('Converted @name (uid @uid) to an account linked to User Access Hub user @sub.', [
      '@name' => $account->getAccountName(),
      '@uid' => $account->id(),
      '@sub' => $sub,
    ]);
    return $account;
  }

  /**
   * Creates an account for a hub user's first login.
   */
  private function create(string $sub, string $email, string $name): UserInterface {
    /** @var \Drupal\user\UserInterface $account */
    $account = $this->entityTypeManager->getStorage('user')->create([
      'name' => $this->uniqueName($name !== '' ? $name : strstr($email, '@', TRUE)),
      'mail' => $email,
      'init' => $email,
      'pass' => Crypt::randomBytesBase64(32),
      'status' => 1,
    ]);
    $account->save();
    if (!$this->insertLink((int) $account->id(), $sub)) {
      // Another request linked this hub user meanwhile: use that account.
      $account->delete();
      $result = $this->find($sub);
      if ($result === NULL) {
        throw new SignInRefused('invalid', 'The account could not be linked.');
      }
      return $result;
    }
    $this->logger->notice('Created @name (uid @uid) for User Access Hub user @sub.', [
      '@name' => $account->getAccountName(),
      '@uid' => $account->id(),
      '@sub' => $sub,
    ]);
    return $account;
  }

  /**
   * Inserts a link; FALSE if the sub is already linked.
   */
  private function insertLink(int $uid, string $sub): bool {
    try {
      $this->database->insert(self::TABLE)->fields([
        'uid' => $uid,
        'sub' => $sub,
        'version' => 0,
        'blocked' => 0,
        'linked' => $this->time->getCurrentTime(),
      ])->execute();
      return TRUE;
    }
    catch (IntegrityConstraintViolationException $exception) {
      return FALSE;
    }
  }

  /**
   * Records the change version applied and whether the hub blocked.
   */
  private function record(int $uid, int $version, bool $blocked) {
    $this->database->update(self::TABLE)
      ->fields(['version' => $version, 'blocked' => (int) $blocked])
      ->condition('uid', $uid)->execute();
  }

  /**
   * Refreshes email and name from the hub, where nothing else has them.
   */
  private function refresh(UserInterface $account, string $email, string $name) {
    $storage = $this->entityTypeManager->getStorage('user');
    if (mb_strtolower((string) $account->getEmail()) !== mb_strtolower($email)) {
      $taken = $storage->getQuery()->accessCheck(FALSE)->condition('mail', $email)->condition('uid', $account->id(), '<>')->count()->execute();
      // A count is a string on some cores and database drivers.
      if ((int) $taken === 0) {
        $account->setEmail($email);
      }
      else {
        $this->logger->warning('Kept the email of @name: @email is used by another account.', [
          '@name' => $account->getAccountName(),
          '@email' => $email,
        ]);
      }
    }
    $wanted = $this->cleanName($name);
    if ($wanted !== '' && $wanted !== $account->getAccountName()) {
      $taken = $storage->getQuery()->accessCheck(FALSE)->condition('name', $wanted)->condition('uid', $account->id(), '<>')->count()->execute();
      if ((int) $taken === 0) {
        $account->setUsername($wanted);
      }
    }
  }

  /**
   * Sets the managed roles; other roles are kept.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account.
   * @param array<mixed> $roles
   *   The roles the hub gives; any that isn't managed is dropped.
   */
  private function setRoles(UserInterface $account, array $roles) {
    $given = $this->managedRoles->filter($roles);
    foreach ($this->managedRoles->ids() as $role) {
      if (in_array($role, $given, TRUE)) {
        $account->addRole($role);
      }
      elseif ($account->hasRole($role)) {
        $account->removeRole($role);
      }
    }
  }

  /**
   * Blocks an account the hub removed, and ends its sessions.
   */
  private function block(UserInterface $account) {
    if ($account->isActive()) {
      $account->block();
      $account->save();
    }
    $this->sessions->endAll((int) $account->id());
    $this->logger->notice('Blocked @name (uid @uid): their access was removed in User Access Hub.', [
      '@name' => $account->getAccountName(),
      '@uid' => $account->id(),
    ]);
  }

  /**
   * A valid username from the hub's display name, or ''.
   */
  private function cleanName(string $name): string {
    // The characters Drupal allows in usernames; anything else is a space.
    $name = trim((string) preg_replace('/[^\x{C0}-\x{F7} a-z0-9@+_.\'-]/iu', ' ', $name));
    $name = (string) preg_replace('/ {2,}/', ' ', $name);
    return mb_substr($name, 0, self::USERNAME_MAX_LENGTH - 4);
  }

  /**
   * A username nobody has, from a display name or email.
   */
  private function uniqueName(string $name): string {
    $base = $this->cleanName($name);
    $base = $base !== '' ? $base : 'user';
    $storage = $this->entityTypeManager->getStorage('user');
    for ($i = 1; $i < 1000; $i++) {
      $candidate = $i === 1 ? $base : "$base $i";
      if ((int) $storage->getQuery()->accessCheck(FALSE)->condition('name', $candidate)->count()->execute() === 0) {
        return $candidate;
      }
    }
    return $base . ' ' . bin2hex(random_bytes(3));
  }

}
