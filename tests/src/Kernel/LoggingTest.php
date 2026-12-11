<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\EventSubscriber\SettingsLog;
use Drupal\user\Entity\Role;
use Drupal\user\Form\UserLoginForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * The useraccesshub log: settings changes, refusals, blocks and unblocks.
 *
 * @group useraccesshub
 */
#[CoversClass(SettingsLog::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class LoggingTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * What was logged: channel, level and message.
   *
   * @var list<array{channel: string, level: string, message: string}>
   */
  private static array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'useraccesshub']);
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    self::$logged = [];
    $this->container->get('logger.factory')->addLogger(new class extends AbstractLogger {

      /**
       * {@inheritdoc}
       *
       * @param mixed $level
       *   The level.
       * @param string|\Stringable $message
       *   The message.
       * @param array<string, mixed> $context
       *   The context.
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $placeholders = array_filter($context, fn (string $key): bool => str_starts_with($key, '@'), ARRAY_FILTER_USE_KEY);
        LoggingTest::record((string) ($context['channel'] ?? ''), (string) $level, strtr((string) $message, array_map('strval', $placeholders)));
      }

    });
  }

  /**
   * Records a message.
   */
  public static function record(string $channel, string $level, string $message): void {
    self::$logged[] = ['channel' => $channel, 'level' => $level, 'message' => $message];
  }

  /**
   * Settings changes are logged, however they're made; installing isn't.
   */
  public function testSettings(): void {
    $this->assertSame([], $this->messages(), 'Nothing on install.');
    $this->config('useraccesshub.settings')->set('roles', ['editor'])->set('session_lifetime', 3600)->save();
    $this->config('useraccesshub.settings')->set('site_id', 'uahs_01hzzzzzzzzzzzzzzzzzzzzzzz')->save();
    $this->assertSame([
      'Changed "Managed roles" from (none) to editor.',
      'Changed "Longest login session (seconds)" from 43200 to 3600.',
    ], $this->messages());
  }

  /**
   * Password logins of linked accounts, blocks and unblocks.
   */
  public function testAccounts(): void {
    $accounts = $this->container->get('useraccesshub.accounts');
    $claims = [
      'sub' => 'uahu_0000000000000000000000000j',
      'email' => 'jo@example.com',
      'name' => 'Jo',
      'roles' => [],
      'version' => 1,
    ];
    $accounts->signIn($claims);
    $accounts->applyChange(['sub' => $claims['sub'], 'version' => 2, 'blocked' => TRUE]);
    $accounts->signIn(['version' => 3] + $claims);
    $state = (new FormState())->setValues(['name' => 'Jo', 'pass' => 'x']);
    $this->container->get('form_builder')->submitForm(UserLoginForm::class, $state);
    $this->assertSame([
      'Created Jo (uid 1) for User Access Hub user uahu_0000000000000000000000000j.',
      'Blocked Jo (uid 1): their access was removed in User Access Hub.',
      'Unblocked Jo (uid 1): they were given access again in User Access Hub.',
      // Core's activation email, which carries a one-time login link.
      'Did not send user_status_activated to Jo, which logs in through User Access Hub.',
      'Refused a password login for Jo, which logs in through User Access Hub.',
    ], $this->messages());
    $this->assertSame((string) RfcLogLevel::NOTICE, self::$logged[0]['level']);
  }

  /**
   * The useraccesshub messages logged.
   *
   * @return list<string>
   *   The messages.
   */
  private function messages(): array {
    return array_values(array_map(
      fn (array $entry): string => $entry['message'],
      array_filter(self::$logged, fn (array $entry): bool => $entry['channel'] === 'useraccesshub'),
    ));
  }

}
