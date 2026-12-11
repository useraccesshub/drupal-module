<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\SignInRefused;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Linking accounts to hub users, and applying changes in order.
 *
 * @group useraccesshub
 */
#[CoversClass(Accounts::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class AccountsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  private const JO = 'uahu_0000000000000000000000000j';
  private const SAM = 'uahu_000000000000000000000000sa';

  /**
   * The service under test.
   */
  private Accounts $accounts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'useraccesshub']);
    foreach (['editor' => 'Editor', 'author' => 'Author', 'administrator' => 'Administrator', 'local' => 'Local'] as $id => $label) {
      Role::create(['id' => $id, 'label' => $label])->save();
    }
    $this->config('useraccesshub.settings')->set('roles', ['editor', 'author'])->save();
    $this->accounts = $this->container->get('useraccesshub.accounts');
  }

  /**
   * First login creates the account with the managed roles only.
   */
  public function testCreate(): void {
    $account = $this->accounts->signIn($this->claims(['roles' => ['editor', 'administrator', 'authenticated']]));
    $this->assertSame('Jo Bloggs', $account->getAccountName());
    $this->assertSame('jo@example.com', $account->getEmail());
    $this->assertTrue($account->isActive());
    $this->assertSame(['authenticated', 'editor'], $account->getRoles());
    $this->assertSame(self::JO, $this->accounts->sub((int) $account->id()));

    // Next login finds it by sub, and refreshes it.
    $again = $this->accounts->signIn($this->claims([
      'email' => 'jo@new.example.com',
      'name' => 'Jo B',
      'roles' => ['author'],
      'version' => 2,
    ]));
    $this->assertSame($account->id(), $again->id());
    $this->assertSame('jo@new.example.com', $again->getEmail());
    $this->assertSame('Jo B', $again->getAccountName());
    $this->assertSame(['authenticated', 'author'], $again->getRoles());
  }

  /**
   * A taken name gets a number; an unusable name falls back.
   */
  public function testNames(): void {
    $this->createUser([], 'Jo Bloggs');
    $this->assertSame('Jo Bloggs 2', $this->accounts->signIn($this->claims())->getAccountName());
    $odd = $this->accounts->signIn($this->claims([
      'sub' => self::SAM,
      'email' => 'sam@example.com',
      'name' => "<b>\u{0142}\u{0142}</b>",
    ]));
    $this->assertSame('b b', $odd->getAccountName());
    $blank = $this->accounts->signIn($this->claims([
      'sub' => 'uahu_000000000000000000000000ab',
      'email' => 'ab@example.com',
      'name' => '',
    ]));
    $this->assertSame('ab', $blank->getAccountName());
  }

  /**
   * An existing account with the email is converted, uid 1 too.
   */
  public function testConvert(): void {
    $values = ['uid' => 1, 'mail' => 'jo@example.com', 'pass' => 'known password'];
    $admin = $this->createUser([], 'admin', FALSE, $values);
    $admin->addRole('local');
    $admin->save();
    $hash = $admin->getPassword();
    $account = $this->accounts->signIn($this->claims(['roles' => ['editor']]));
    $this->assertSame('1', (string) $account->id());
    $this->assertNotSame($hash, User::load(1)?->getPassword(), 'The password is replaced.');
    $this->assertSame(['authenticated', 'local', 'editor'], User::load(1)?->getRoles(), 'Other roles are kept.');

    // An account already linked to someone else isn't taken over.
    $this->assertRefused('conflict', $this->claims(['sub' => self::SAM]));
  }

  /**
   * Changes apply only when newer; a token older than a removal can't undo it.
   */
  public function testVersions(): void {
    $account = $this->accounts->signIn($this->claims(['version' => 3, 'roles' => ['editor']]));
    $uid = (int) $account->id();

    $same = ['sub' => self::JO, 'version' => 3, 'roles' => []];
    $this->assertFalse($this->accounts->applyChange($same), 'Same version: already applied.');
    $newer = ['sub' => self::JO, 'version' => 4, 'roles' => ['author', 'administrator']];
    $this->assertTrue($this->accounts->applyChange($newer));
    $this->assertSame(['authenticated', 'author'], $this->reload($uid)->getRoles());

    // Removed: blocked.
    $this->assertTrue($this->accounts->applyChange(['sub' => self::JO, 'version' => 5, 'blocked' => TRUE]));
    $this->assertFalse($this->reload($uid)->isActive());
    $this->assertTrue($this->accounts->isBlockedByHub($uid));

    // A retried older role change can't undo the removal.
    $this->assertFalse($this->accounts->applyChange(['sub' => self::JO, 'version' => 4, 'roles' => ['author']]));
    $this->assertFalse($this->reload($uid)->isActive());

    // Neither can a token issued before it.
    $this->assertRefused('removed', $this->claims(['version' => 4]));

    // Access given again: a newer token unblocks.
    $back = $this->accounts->signIn($this->claims(['version' => 6, 'roles' => ['editor']]));
    $this->assertTrue($back->isActive());
    $this->assertFalse($this->accounts->isBlockedByHub($uid));
    $this->assertSame(['authenticated', 'editor'], $back->getRoles());
  }

  /**
   * A site admin's block isn't lifted by the hub.
   */
  public function testLocalBlock(): void {
    $account = $this->accounts->signIn($this->claims());
    $account->block()->save();
    $this->assertRefused('blocked', $this->claims(['version' => 9]));
  }

  /**
   * Changes for people not linked here, or malformed, do nothing.
   */
  public function testIgnoredChanges(): void {
    $this->assertFalse($this->accounts->applyChange(['sub' => self::SAM, 'version' => 1, 'blocked' => TRUE]));
    $this->accounts->signIn($this->claims());
    $this->assertFalse($this->accounts->applyChange(['sub' => self::JO, 'version' => '9', 'blocked' => TRUE]));
    $this->assertFalse($this->accounts->applyChange(['sub' => self::JO, 'version' => 9]));
    $this->assertFalse($this->accounts->applyChange(['version' => 9, 'blocked' => TRUE]));
  }

  /**
   * Incomplete tokens are refused; deleting an account removes its link.
   */
  public function testInvalidAndDelete(): void {
    foreach ([['sub' => 'nope'], ['email' => 'not an email'], ['sub' => NULL]] as $bad) {
      $this->assertRefused('invalid', $this->claims($bad));
    }
    $account = $this->accounts->signIn($this->claims());
    $account->delete();
    $this->assertNull($this->accounts->find(self::JO));
    $this->assertNull($this->accounts->sub((int) $account->id()));
  }

  /**
   * Asserts a sign-in is refused for a reason.
   *
   * @param string $reason
   *   The reason.
   * @param array<string, mixed> $claims
   *   The token's claims.
   */
  private function assertRefused(string $reason, array $claims): void {
    try {
      $this->accounts->signIn($claims);
      $this->fail("Signed in when it should be refused as $reason.");
    }
    catch (SignInRefused $e) {
      $this->assertSame($reason, $e->reason, $e->getMessage());
    }
  }

  /**
   * Claims for Jo.
   *
   * @param array<string, mixed> $changes
   *   Claims to change; NULL removes one.
   *
   * @return array<string, mixed>
   *   The claims.
   */
  private function claims(array $changes = []): array {
    $claims = $changes + [
      'sub' => self::JO,
      'email' => 'jo@example.com',
      'name' => 'Jo Bloggs',
      'roles' => [],
      'version' => 1,
    ];
    return array_filter($claims, fn ($value) => $value !== NULL);
  }

  /**
   * A fresh copy of an account.
   */
  private function reload(int $uid): UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$uid]);
    $account = $storage->load($uid);
    $this->assertInstanceOf(UserInterface::class, $account);
    return $account;
  }

}
