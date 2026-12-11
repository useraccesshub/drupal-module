<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\useraccesshub\Form\RolesForm;
use Drupal\useraccesshub\ManagedRoles;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The managed roles: the list, the ceiling and the tab.
 *
 * @group useraccesshub
 */
#[CoversClass(ManagedRoles::class)]
#[CoversClass(RolesForm::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class ManagedRolesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'useraccesshub']);
    Role::create(['id' => 'store_manager', 'label' => 'Store manager', 'weight' => 5])->save();
    Role::create(['id' => 'content_editor', 'label' => 'Content editor', 'weight' => 3])->save();
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'weight' => 9])->save();
  }

  /**
   * Nothing is managed on install; the built-in roles never are.
   */
  public function testList(): void {
    $roles = $this->container->get('useraccesshub.managed_roles');
    $this->assertSame([], $roles->ids());
    $this->assertSame(['content_editor', 'store_manager', 'administrator'], array_keys($roles->available()));

    $listed = ['store_manager', 'authenticated', 'anonymous', 'gone', 'content_editor'];
    $this->config('useraccesshub.settings')->set('roles', $listed)->save();
    $this->assertSame(['content_editor', 'store_manager'], $roles->ids(), 'Existing, manageable roles, in the site\'s order.');
    $this->assertSame([
      ['machine_name' => 'content_editor', 'label' => 'Content editor', 'admin_level' => FALSE],
      ['machine_name' => 'store_manager', 'label' => 'Store manager', 'admin_level' => FALSE],
    ], $roles->report());
  }

  /**
   * The ceiling drops any role that isn't managed.
   */
  public function testCeiling(): void {
    $this->config('useraccesshub.settings')->set('roles', ['content_editor'])->save();
    $roles = $this->container->get('useraccesshub.managed_roles');
    $sent = ['administrator', 'content_editor', 'authenticated', 'content_editor', 7, NULL, 'gone'];
    $this->assertSame(['content_editor'], $roles->filter($sent));
    $this->assertSame([], $roles->filter([]));
  }

  /**
   * A deleted role leaves the list.
   */
  public function testDeletedRole(): void {
    $this->config('useraccesshub.settings')->set('roles', ['content_editor', 'store_manager'])->save();
    Role::load('store_manager')?->delete();
    $this->assertSame(['content_editor'], $this->config('useraccesshub.settings')->get('roles'));
  }

  /**
   * When the hub last read the list.
   */
  public function testRead(): void {
    $roles = $this->container->get('useraccesshub.managed_roles');
    $this->assertNull($roles->lastRead());
    $roles->recordRead();
    $this->assertIsInt($roles->lastRead());
  }

  /**
   * The tab saves a plain list of the ticked roles.
   */
  public function testForm(): void {
    $this->setCurrentUser($this->createUser(['administer user access hub']));
    $form_state = (new FormState())->setValues([
      'roles' => ['content_editor' => 'content_editor', 'administrator' => 'administrator'],
    ]);
    $this->container->get('form_builder')->submitForm(RolesForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame(['content_editor', 'administrator'], $this->config('useraccesshub.settings')->get('roles'));

    $form = $this->container->get('form_builder')->getForm(RolesForm::class);
    $this->assertSame(['content_editor', 'administrator'], array_values(array_filter($form['roles']['#default_value'])));
    $this->assertArrayNotHasKey('authenticated', $form['roles']['#options']);
    $this->assertStringContainsString('not read yet', (string) $form['roles']['#description']);
  }

}
