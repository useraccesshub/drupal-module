<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\Origins;
use Drupal\useraccesshub\Plugin\views\filter\HubStatus;
use Drupal\useraccesshub\UserForms;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * The login button, the linked-account form and the People filter.
 *
 * @group useraccesshub
 */
#[CoversClass(UserForms::class)]
#[CoversClass(HubStatus::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class UserFormsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub', 'views'];

  private const ORIGIN = 'https://shop.example.com';

  /**
   * An account linked to the hub.
   */
  private UserInterface $linked;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'useraccesshub', 'views']);
    // The site's administrator, uid 1, so the other accounts aren't.
    $this->createUser([], 'admin');
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    Role::create(['id' => 'support', 'label' => 'Support'])->save();
    $this->config('useraccesshub.settings')->set('roles', ['editor'])->save();
    $this->linked = $this->container->get('useraccesshub.accounts')->signIn([
      'sub' => 'uahu_0000000000000000000000000j',
      'email' => 'jo@example.com',
      'name' => 'Jo',
      'roles' => ['editor'],
      'version' => 1,
    ]);
  }

  /**
   * The button shows only when the site and this address are connected.
   */
  public function testLoginButton(): void {
    $this->assertArrayNotHasKey('useraccesshub', $this->loginForm('/user/login'), 'Not connected.');

    $this->config('useraccesshub.settings')->set('site_id', 'uahs_01hzzzzzzzzzzzzzzzzzzzzzzz')->save();
    $form = $this->loginForm('/user/login');
    $this->assertArrayNotHasKey('useraccesshub', $form, 'This address isn\'t registered.');
    $this->assertContains(Origins::CACHE_TAG, $form['#cache']['tags']);
    $this->assertContains('config:useraccesshub.settings', $form['#cache']['tags']);

    $this->container->get('useraccesshub.origins')->add(self::ORIGIN);
    $form = $this->loginForm('/user/login?destination=/node/7');
    $button = $form['useraccesshub']['useraccesshub_button'];
    $this->assertSame('/spoke/login?return_to=/node/7', $button['#url']->toString());
    $this->assertStringContainsString('Log in with User Access Hub', (string) $button['#title']);
    $this->assertSame(-100, $form['useraccesshub']['#weight']);

    $form = $this->loginForm('/user/login?destination=//evil.example.com');
    $this->assertSame('/spoke/login', $form['useraccesshub']['useraccesshub_button']['#url']->toString(), 'Only local paths.');
    $form = $this->loginForm('/user/login');
    $this->assertSame('/spoke/login', $form['useraccesshub']['useraccesshub_button']['#url']->toString());
  }

  /**
   * Registering an address invalidates pages that show the button.
   */
  public function testOriginsInvalidate(): void {
    $cache = $this->container->get('cache.render');
    $cache->set('page', 'x', -1, [Origins::CACHE_TAG]);
    $this->container->get('useraccesshub.origins')->add(self::ORIGIN);
    $this->assertFalse($cache->get('page'));
    $cache->set('page', 'x', -1, [Origins::CACHE_TAG]);
    $this->container->get('useraccesshub.origins')->clear();
    $this->assertFalse($cache->get('page'));
  }

  /**
   * A linked account's form: notice, fields locked, roles marked, facts.
   */
  public function testAccountForm(): void {
    $this->setCurrentUser($this->createUser(['administer users', 'administer permissions']));
    $form = $this->container->get('entity.form_builder')->getForm($this->linked);
    $this->assertStringContainsString('This account logs in through User Access Hub', (string) $this->render($form['useraccesshub_notice']));
    $this->assertTrue($form['account']['name']['#disabled']);
    $this->assertTrue($form['account']['mail']['#disabled']);
    $this->assertFalse($form['account']['pass']['#access']);
    $this->assertStringContainsString('From the hub', (string) $form['account']['roles']['#options']['editor']);
    $this->assertSame('Support', (string) $form['account']['roles']['#options']['support']);
    $facts = (string) $this->render($form['useraccesshub']);
    $this->assertStringContainsString('uahu_0000000000000000000000000j', $facts);
    $this->assertStringContainsString('Never', $facts);

    $other = $this->container->get('entity.form_builder')->getForm($this->createUser([], 'local'));
    $this->assertArrayNotHasKey('useraccesshub_notice', $other);
    $this->assertArrayNotHasKey('#disabled', $other['account']['mail']);
  }

  /**
   * The People list gets the filter at runtime.
   */
  public function testPeopleFilter(): void {
    $this->container->get('module_installer')->install(['user']);
    $this->container->get('config.installer')->installOptionalConfig();
    $local = $this->createUser([], 'local');
    $removed = $this->container->get('useraccesshub.accounts')->signIn([
      'sub' => 'uahu_000000000000000000000000rm',
      'email' => 'rm@example.com',
      'name' => 'Removed',
      'roles' => [],
      'version' => 1,
    ]);
    $removal = ['sub' => 'uahu_000000000000000000000000rm', 'version' => 2, 'blocked' => TRUE];
    $this->container->get('useraccesshub.accounts')->applyChange($removal);

    $this->assertSame([(int) $this->linked->id()], $this->people('linked'));
    $this->assertSame([(int) $removed->id()], $this->people('blocked'));
    $this->assertSame([1, (int) $local->id()], $this->people('not_linked'));
    $this->assertCount(4, $this->people(NULL));
    $this->assertArrayNotHasKey('useraccesshub_status', $this->container->get('config.factory')
      ->get('views.view.user_admin_people')->get('display.default.display_options.filters'), 'The stored view is unchanged.');
  }

  /**
   * The uids the People list shows for a User Access Hub filter value.
   *
   * @return list<int>
   *   Sorted uids.
   */
  private function people(?string $status): array {
    $view = Views::getView('user_admin_people');
    $this->assertNotNull($view);
    $view->setDisplay('page_1');
    $view->setExposedInput($status === NULL ? [] : ['useraccesshub' => $status]);
    // As a page display does: preExecute() is where hook_views_pre_view runs.
    $view->preExecute();
    $view->execute();
    $this->assertArrayHasKey('useraccesshub_status', $view->filter);
    $uids = array_map(fn ($row) => (int) $row->_entity->id(), $view->result);
    sort($uids);
    return $uids;
  }

  /**
   * The login form as built for a request.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function loginForm(string $uri): array {
    $request = Request::create(self::ORIGIN . $uri);
    $request->attributes->set('_route', 'user.login');
    $request->attributes->set('_route_object', new Route('/user/login'));
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_route_match')->resetRouteMatch();
    $form = [];
    $this->container->get('useraccesshub.user_forms')->loginForm($form);
    unset($form['#attached']);
    return $form + ['#cache' => ['tags' => []]];
  }

}
