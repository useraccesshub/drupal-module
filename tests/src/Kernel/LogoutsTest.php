<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\useraccesshub\Traits\SessionRowsTrait;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\Logouts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The emergency stop ends the sessions the hub made, and only those.
 */
#[CoversClass(Logouts::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class LogoutsTest extends KernelTestBase {

  use SessionRowsTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  private const JO = 'uahu_0000000000000000000000000j';
  private const NOW = 1794912120;

  /**
   * The service under test.
   */
  private Logouts $logouts;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'useraccesshub']);
    $this->logouts = $this->container->get('useraccesshub.logouts');
  }

  /**
   * Sessions are compared by their token's time, on the hub's clock.
   */
  public function testSessions(): void {
    $this->assertSame(0, $this->logouts->apply(self::NOW - 1000, self::NOW), 'A site without a sessions table.');
    $this->installSessions();
    $this->createUser([], 'admin');
    $jo = (int) $this->container->get('useraccesshub.accounts')->signIn([
      'sub' => self::JO,
      'email' => 'jo@example.com',
      'name' => 'Jo',
      'roles' => [],
      'version' => 1,
    ])->id();
    $local = (int) $this->createUser([], 'local')->id();
    // The site's own clock (sso) is an hour out, which doesn't matter.
    $mark = ['sso' => self::NOW + 3600, 'sub' => self::JO];
    $this->addSession('before', $jo, $mark + ['iat' => self::NOW - 1]);
    $this->addSession('same', $jo, $mark + ['iat' => self::NOW]);
    $this->addSession('after', $jo, $mark + ['iat' => self::NOW + 1]);
    $this->addSession('unknown', $jo, $mark);
    $this->addSession('glass', $jo, ['break_glass' => self::NOW - 60]);
    $this->addSession('local', $local, NULL);
    $this->addSession('unlinked', $local, $mark + ['iat' => self::NOW - 1]);

    $this->assertSame(3, $this->logouts->apply(self::NOW, self::NOW));
    $this->assertSame(['after', 'glass', 'local', 'unlinked'], $this->sessionIds());

    // Late, repeated and earlier messages end nothing more.
    $this->assertSame(0, $this->logouts->apply(self::NOW, self::NOW + 900));
    $this->assertSame(0, $this->logouts->apply(self::NOW - 500, self::NOW + 900));
    $this->assertTrue($this->logouts->covers(self::NOW), 'An earlier time doesn\'t replace a later one.');
    $this->assertCount(4, $this->sessionIds());

    $account = $this->container->get('entity_type.manager')->getStorage('user')->load($jo);
    $this->assertTrue($account->isActive(), 'Accounts aren\'t touched.');
  }

  /**
   * What's covered, before and after a stop.
   */
  public function testCovers(): void {
    $this->assertFalse($this->logouts->covers(1), 'Nothing until the hub says so.');
    $this->assertFalse($this->logouts->covers(NULL));
    $this->logouts->apply(self::NOW, self::NOW);
    $this->assertTrue($this->logouts->covers(self::NOW - 1));
    $this->assertTrue($this->logouts->covers(self::NOW));
    $this->assertFalse($this->logouts->covers(self::NOW + 1));
    $this->assertTrue($this->logouts->covers(NULL), 'A session that doesn\'t say when.');

    // Kept over a cache clear.
    drupal_flush_all_caches();
    $this->assertTrue($this->container->get('useraccesshub.logouts')->covers(self::NOW));

    $this->logouts->forget();
    $this->assertFalse($this->logouts->covers(self::NOW));
  }

  /**
   * Times that aren't valid change nothing.
   */
  public function testInvalid(): void {
    foreach ([NULL, '', '1794912120', 1.5, 0, -1, [], TRUE, self::NOW + 31] as $bad) {
      $this->assertNull($this->logouts->apply($bad, self::NOW), (string) json_encode($bad));
    }
    $this->assertFalse($this->logouts->covers(self::NOW - 1));
    $this->assertSame(0, $this->logouts->apply(self::NOW + 30, self::NOW), 'Within the leeway.');
  }

}
