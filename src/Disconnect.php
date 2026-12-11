<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\user\UserInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;

/**
 * Disconnecting from the hub (sso-protocol.md §15, Disconnect).
 *
 * Removes the site ID and what the hub told the site, keeping managed roles
 * and login settings, and does one of three things to the accounts linked
 * to the hub: keeps them as normal accounts, blocks them, or deletes them
 * with their content attributed to Anonymous. Accounts the hub blocked stay
 * blocked, or are deleted with the rest. The administrator doing it, and
 * uid 1, are never blocked or deleted: they're kept.
 */
final class Disconnect {

  /**
   * What can happen to the linked accounts.
   */
  public const ACCOUNTS = ['keep', 'block', 'delete'];

  /**
   * Constructs the service.
   *
   * The last argument is core's AccountCancellation, from Drupal 11.5.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Accounts $accounts,
    private readonly Origins $origins,
    private readonly StateInterface $state,
    private readonly KeyValueExpirableFactoryInterface $keyValueExpirable,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Sessions $sessions,
    private readonly AccountProxyInterface $currentUser,
    private readonly RequestStack $requestStack,
    private readonly LoggerInterface $logger,
    private readonly ?object $accountCancellation = NULL,
  ) {}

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
    foreach ($this->entityTypeManager->getStorage('user')->loadMultiple(array_keys($all)) as $uid => $account) {
      $uid = (int) $uid;
      $name = (string) $account->getAccountName();
      $linked[$all[$uid] ? 'blocked' : 'active'][$uid] = $name;
      if ($this->spared($uid)) {
        $linked['spared'][$uid] = $name;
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
   * @return list<int>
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
      $storage = $this->entityTypeManager->getStorage('user');
      foreach (array_diff_key($linked['active'], $linked['spared']) as $uid => $name) {
        $account = $storage->load($uid);
        if ($account instanceof UserInterface && $account->isActive()) {
          $account->block()->save();
          $this->sessions->endAll($uid);
          $blocked[] = $name;
        }
      }
    }
    elseif ($accounts === 'delete') {
      $delete = array_keys(array_diff_key($linked['active'] + $linked['blocked'], $linked['spared']));
    }
    $this->logger->warning('Disconnected from User Access Hub. Linked accounts: @count, @what.', [
      '@count' => count($linked['active']) + count($linked['blocked']),
      '@what' => match ($accounts) {
        'keep' => 'kept as normal accounts',
        'block' => 'blocked ' . (implode(', ', $blocked) ?: 'none'),
        'delete' => count($delete) . ' to be deleted, their content attributed to Anonymous',
      },
    ]);
    return $delete;
  }

  /**
   * The command line's uah:disconnect, for Drush 13 and Drupal's dr alike.
   *
   * @param string $accounts
   *   One of ACCOUNTS.
   * @param callable(string): bool $confirm
   *   Asks to confirm.
   * @param callable(string): void $say
   *   Prints a line.
   * @param callable(string): void $done
   *   Prints the result.
   *
   * @return bool
   *   Whether it disconnected.
   */
  public function command(string $accounts, callable $confirm, callable $say, callable $done): bool {
    if (!in_array($accounts, self::ACCOUNTS, TRUE)) {
      throw new \InvalidArgumentException('--accounts is keep, block or delete.');
    }
    if ($this->configFactory->get('useraccesshub.settings')->get('site_id') === '') {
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
    $done('Disconnected from User Access Hub.');
    return TRUE;
  }

  /**
   * Queues deleting accounts, their content attributed to Anonymous.
   *
   * As Drupal's own cancellation, a batch: a form runs it after submitting;
   * the command line calls processNow().
   *
   * @param list<int> $uids
   *   The accounts.
   */
  public function queueDelete(array $uids): void {
    foreach ($uids as $uid) {
      if ($this->accountCancellation !== NULL && method_exists($this->accountCancellation, 'cancel')) {
        $this->accountCancellation->cancel([], $uid, 'user_cancel_reassign');
        continue;
      }
      // @phpstan-ignore function.deprecated (Drupal 11.0 to 11.4 have no AccountCancellation.)
      user_cancel([], $uid, 'user_cancel_reassign');
    }
  }

  /**
   * Runs the queued batch in this process, for the command line.
   */
  public function processNow(): void {
    $batch = &batch_get();
    if (!$batch) {
      return;
    }
    $batch['progressive'] = FALSE;
    // batch_process() builds a URL from the current route, which a command
    // line request has none of.
    $request = $this->requestStack->getCurrentRequest();
    if ($request !== NULL && !$request->attributes->has(RouteObjectInterface::ROUTE_OBJECT)) {
      $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('<none>'));
      $request->attributes->set(RouteObjectInterface::ROUTE_NAME, '<none>');
    }
    batch_process();
  }

  /**
   * Removes the site ID and everything the hub told the site.
   *
   * Managed roles and login settings stay, in case it connects again.
   */
  public function forget(): void {
    $this->configFactory->getEditable('useraccesshub.settings')->set('site_id', '')->save();
    $this->origins->clear();
    $this->state->deleteMultiple([
      Connector::STATE_PENDING,
      Connector::STATE_CONNECTED,
      Checks::STATE_RAN,
      Checks::STATE_LAST_MESSAGE,
      Checks::STATE_VERIFIED,
      ManagedRoles::STATE_READ,
    ]);
    $this->keyValueExpirable->get(Connector::COLLECTION)->deleteAll();
    $this->keyValueExpirable->get(SignIn::COLLECTION)->deleteAll();
  }

  /**
   * Whether an account is never blocked or deleted here.
   */
  private function spared(int $uid): bool {
    return $uid === 1 || $uid === (int) $this->currentUser->id();
  }

}
