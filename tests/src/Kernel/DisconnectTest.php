<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Disconnect;
use Drupal\useraccesshub\Form\DisconnectForm;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Disconnecting, and what happens to the linked accounts.
 *
 * @group useraccesshub
 */
#[CoversClass(Disconnect::class)]
#[CoversClass(DisconnectForm::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class DisconnectTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * Linked accounts by name: alex and sam active, chris blocked by the hub.
   *
   * @var array<string, \Drupal\user\UserInterface>
   */
  private array $linked = [];

  /**
   * The administrator disconnecting, also linked.
   */
  private UserInterface $me;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
    // Batches took their IDs from the sequences table before Drupal 10.1.
    if (version_compare(\Drupal::VERSION, '10.1', '<')) {
      $this->installSchema('system', ['sequences']);
    }
    $this->installConfig(['system', 'user', 'useraccesshub']);
    $this->createUser([], 'admin');
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $this->config('useraccesshub.settings')
      ->set('site_id', 'uahs_01hzzzzzzzzzzzzzzzzzzzzzzz')
      ->set('roles', ['editor'])
      ->set('session_lifetime', 3600)
      ->save();
    $accounts = $this->container->get('useraccesshub.accounts');
    foreach (['alex', 'sam', 'chris', 'me'] as $i => $name) {
      $this->linked[$name] = $accounts->signIn([
        'sub' => 'uahu_00000000000000000000000' . $i . 'ab',
        'email' => "$name@example.com",
        'name' => $name,
        'roles' => ['editor'],
        'version' => 1,
      ]);
    }
    $accounts->applyChange(['sub' => 'uahu_000000000000000000000002ab', 'version' => 2, 'blocked' => TRUE]);
    $this->me = $this->linked['me'];
    unset($this->linked['me']);
    $this->setCurrentUser($this->me);
    $this->container->get('useraccesshub.origins')->add('https://shop.example.com');
    $this->container->get('state')->set(Connector::STATE_CONNECTED, ['time' => 1]);
    $this->container->get('state')->set(Checks::STATE_LAST_MESSAGE, ['time' => 1, 'type' => 'roles']);
  }

  /**
   * The question lists the accounts, the hub-blocked and the spared.
   */
  public function testLinked(): void {
    $linked = $this->container->get('useraccesshub.disconnect')->linked();
    $this->assertSame(['alex', 'sam', 'me'], array_values($linked['active']));
    $this->assertSame(['chris'], array_values($linked['blocked']));
    $this->assertSame(['me'], array_values($linked['spared']));

    $form = DisconnectForm::question([], $linked);
    $this->assertSame('What should happen to the 3 accounts linked to the hub?', (string) $form['useraccesshub_accounts']['#title']);
    $this->assertSame('keep', $form['useraccesshub_accounts']['#default_value']);
    $notes = implode(' ', array_map('strval', $form['useraccesshub_notes']['#items']));
    $this->assertStringContainsString('chris, which the hub blocked, stays blocked', $notes);
    $this->assertStringContainsString('me (your own account', $notes);

    $none = DisconnectForm::question([], ['active' => [], 'blocked' => [], 'spared' => []]);
    $this->assertSame('value', $none['useraccesshub_accounts']['#type']);
  }

  /**
   * Keep: normal accounts, roles and settings kept, the hub forgotten.
   */
  public function testKeep(): void {
    $this->assertSame([], $this->container->get('useraccesshub.disconnect')->disconnect('keep'));
    $this->assertForgotten();
    foreach ($this->load() as $name => $account) {
      $this->assertSame($name !== 'chris', $account->isActive(), $name);
      $this->assertTrue($account->hasRole('editor'));
    }
  }

  /**
   * Block: active accounts blocked, except the one doing it.
   */
  public function testBlock(): void {
    $this->container->get('useraccesshub.disconnect')->disconnect('block');
    $this->assertForgotten();
    foreach ($this->load() as $name => $account) {
      $this->assertSame($name === 'me', $account->isActive(), $name);
    }
  }

  /**
   * Delete: every linked account, hub-blocked too, except the one doing it.
   */
  public function testDelete(): void {
    $disconnect = $this->container->get('useraccesshub.disconnect');
    $delete = $disconnect->disconnect('delete');
    $expected = array_map(fn (UserInterface $account): int => (int) $account->id(), array_values($this->linked));
    $this->assertSame($expected, $delete);
    $disconnect->queueDelete($delete);
    $disconnect->processNow();
    $this->assertSame(['me'], array_keys($this->load()));
  }

  /**
   * The command line asks first; refusing changes nothing.
   */
  public function testCommand(): void {
    $disconnect = $this->container->get('useraccesshub.disconnect');
    $said = [];
    $say = function (string $line) use (&$said): void {
      $said[] = $line;
    };
    $this->assertFalse($disconnect->command('block', fn () => FALSE, $say, $say));
    $this->assertSame('uahs_01hzzzzzzzzzzzzzzzzzzzzzzz', $this->config('useraccesshub.settings')->get('site_id'));
    $this->assertStringContainsString('Accounts linked to the hub: 3 (alex, sam, me)', $said[0]);

    $this->assertTrue($disconnect->command('delete', fn () => TRUE, $say, $say));
    $this->assertSame(['me'], array_keys($this->load()));
    $this->assertFalse($disconnect->command('keep', fn () => TRUE, $say, $say), 'Not connected any more.');

    $this->expectException(\InvalidArgumentException::class);
    $disconnect->command('remove', fn () => TRUE, $say, $say);
  }

  /**
   * The confirmation form submits the choice.
   */
  public function testForm(): void {
    $state = (new FormState())->setValues(['useraccesshub_accounts' => 'block', 'confirm' => 1]);
    $this->container->get('form_builder')->submitForm(DisconnectForm::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->assertForgotten();
    $this->assertFalse($this->load()['alex']->isActive());
  }

  /**
   * Uninstalling asks the question; uninstalling without asking keeps them.
   */
  public function testUninstall(): void {
    $this->container->get('keyvalue.expirable')->get('modules_uninstall')->set((string) $this->me->id(), ['useraccesshub']);
    $form = ['#submit' => ['::submitForm']];
    useraccesshub_form_system_modules_uninstall_confirm_form_alter($form, new FormState());
    $this->assertSame('radios', $form['useraccesshub']['question']['useraccesshub_accounts']['#type']);
    $this->assertSame([
      'useraccesshub_uninstall_confirm_submit',
      '::submitForm',
      'useraccesshub_uninstall_confirm_delete',
    ], $form['#submit']);

    $other = ['#submit' => ['::submitForm']];
    $this->container->get('keyvalue.expirable')->get('modules_uninstall')->set((string) $this->me->id(), ['node']);
    useraccesshub_form_system_modules_uninstall_confirm_form_alter($other, new FormState());
    $this->assertArrayNotHasKey('useraccesshub', $other);

    $this->container->get('module_installer')->uninstall(['useraccesshub']);
    $warnings = $this->container->get('messenger')->messagesByType('warning');
    $this->assertStringContainsString('The 4 accounts linked to User Access Hub were kept', (string) $warnings[0]);
    $this->assertTrue($this->load()['alex']->isActive());
  }

  /**
   * Asserts the hub was forgotten, and the managed roles kept.
   */
  private function assertForgotten(): void {
    $settings = $this->config('useraccesshub.settings');
    $this->assertSame('', $settings->get('site_id'));
    $this->assertSame(['editor'], $settings->get('roles'));
    $this->assertSame(3600, $settings->get('session_lifetime'));
    $this->assertSame([], $this->container->get('useraccesshub.origins')->all());
    $this->assertNull($this->container->get('state')->get(Connector::STATE_CONNECTED));
    $this->assertNull($this->container->get('state')->get(Checks::STATE_LAST_MESSAGE));
    $this->assertSame([], $this->container->get('useraccesshub.accounts')->all());
  }

  /**
   * The accounts, freshly loaded, by name.
   *
   * @return array<string, \Drupal\user\UserInterface>
   *   Those that still exist.
   */
  private function load(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $accounts = [];
    foreach ($this->linked + ['me' => $this->me] as $name => $account) {
      $loaded = $storage->load($account->id());
      if ($loaded instanceof UserInterface) {
        $accounts[$name] = $loaded;
      }
    }
    return $accounts;
  }

}
