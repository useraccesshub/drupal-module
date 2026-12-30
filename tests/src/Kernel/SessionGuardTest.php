<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\useraccesshub\Traits\LegacySchema;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\useraccesshub\Traits\FakeTime;
use Drupal\useraccesshub\Accounts;
use Drupal\useraccesshub\EventSubscriber\SessionGuard;
use Drupal\useraccesshub\SignIn;
use Drupal\user\Form\UserLoginForm;
use Drupal\user\UserInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Linked accounts only use sessions the hub made.
 *
 * @group useraccesshub
 */
final class SessionGuardTest extends KernelTestBase {

  use LegacySchema;
  use AssertMailTrait;
  use UserCreationTrait;
  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];
  private const JO = 'uahu_0000000000000000000000000j';
  /**
   * A linked account.
   *
   * @var \Drupal\user\UserInterface
   */
  private $linked;
  /**
   * The clock.
   *
   * @var \Drupal\Tests\useraccesshub\Traits\FakeTime
   */
  private $clock;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installLegacySchema();
    // Drupal 9.0 destroys a real PHP session at logout (see guard()),
    // which Drupal's session handler keeps in this table.
    if (version_compare(\Drupal::VERSION, '9.1', '<')) {
      $this->installSchema('system', ['sessions']);
    }
    $this->installEntitySchema('user');
    $this->installSchema('useraccesshub', [Accounts::TABLE]);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'useraccesshub']);
    $this->container->get('router.builder')->rebuild();
    $this->createUser([], 'admin');
    $this->linked = $this->container->get('useraccesshub.accounts')->signIn([
      'sub' => self::JO,
      'email' => 'jo@example.com',
      'name' => 'Jo',
      'roles' => [],
      'version' => 1,
    ]);
    $this->clock = new FakeTime();
  }

  /**
   * A session the hub made works for the session length, then ends.
   */
  public function testHubSession(): void {
    $this->config('useraccesshub.settings')->set('session_lifetime', 3600)->save();
    $mark = ['sso' => $this->clock->now, 'sub' => self::JO];
    $this->assertNull($this->guard($this->linked, $mark)->getResponse());

    $this->clock->now += 3600;
    $this->assertNull($this->guard($this->linked, $mark)->getResponse());

    $this->clock->now += 1;
    $event = $this->guard($this->linked, $mark);
    $this->assertInstanceOf(RedirectResponse::class, $event->getResponse());
    $this->assertStringContainsString('/user/login?useraccesshub=ended&destination=', $event->getResponse()->headers->get('Location') ?? '');
    $this->assertTrue($this->container->get('current_user')->isAnonymous(), 'Logged out.');
    $this->assertStringContainsString('useraccesshub=ended', $event->getResponse()->headers->get('Location') ?? '');
  }

  /**
   * A session from before everyone was logged out ends; break-glass doesn't.
   */
  public function testLoggedOut(): void {
    $before = $this->clock->now - 100;
    $this->container->get('useraccesshub.logouts')->apply($before, $before);
    $mark = ['sso' => $this->clock->now, 'sub' => self::JO];
    foreach ([$mark, $mark + ['iat' => $before]] as $old) {
      $event = $this->guard($this->linked, $old);
      $this->assertInstanceOf(RedirectResponse::class, $event->getResponse(), (string) json_encode($old));
      $this->assertStringContainsString('useraccesshub=ended', $event->getResponse()->headers->get('Location') ?? '');
      $this->assertTrue($this->container->get('current_user')->isAnonymous());
    }
    $this->assertNull($this->guard($this->linked, $mark + ['iat' => $before + 1])->getResponse());
    $this->assertNull($this->guard($this->linked, ['break_glass' => $this->clock->now - 200])->getResponse());
  }

  /**
   * Sessions not made by the hub are ended; another sub's mark doesn't count.
   */
  public function testOtherSessions(): void {
    $marks = [
      NULL,
      [],
      ['sso' => $this->clock->now, 'sub' => 'uahu_000000000000000000000000sa'],
      ['sso' => 'now', 'sub' => self::JO],
    ];
    foreach ($marks as $mark) {
      $event = $this->guard($this->linked, $mark);
      $this->assertInstanceOf(RedirectResponse::class, $event->getResponse(), (string) json_encode($mark));
      $this->assertTrue($this->container->get('current_user')->isAnonymous());
      $this->assertStringContainsString('useraccesshub=not_hub', $event->getResponse()->headers->get('Location') ?? '');
    }
    $this->assertStringContainsString('logs in through User Access Hub', (string) SessionGuard::message('not_hub'));
  }

  /**
   * Break-glass sessions last an hour.
   */
  public function testBreakGlass(): void {
    $mark = ['break_glass' => $this->clock->now];
    $this->clock->now += 3600;
    $within = $this->guard($this->linked, $mark);
    $this->assertNull($within->getResponse());
    $this->clock->now += 1;
    $after = $this->guard($this->linked, $mark);
    $this->assertInstanceOf(RedirectResponse::class, $after->getResponse());
  }

  /**
   * A one-time login link marks break-glass for linked accounts only.
   */
  public function testBreakGlassMark(): void {
    $request = Request::create('/user/reset/1/2/3/login');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set('_route', 'user.reset.login');
    $route = $this->container->get('router.route_provider')->getRouteByName('user.reset.login');
    $request->attributes->set('_route_object', $route);
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_route_match')->resetRouteMatch();

    useraccesshub_user_login($this->linked);
    $mark = $request->getSession()->get(SignIn::SESSION_KEY);
    $this->assertIsInt($mark['break_glass'] ?? NULL);

    $request->getSession()->remove(SignIn::SESSION_KEY);
    useraccesshub_user_login($this->createUser([], 'local'));
    $this->assertNull($request->getSession()->get(SignIn::SESSION_KEY), 'Unlinked accounts aren\'t marked.');
  }

  /**
   * Session-less logins are refused for linked accounts only.
   */
  public function testSessionLess(): void {
    $event = $this->guard($this->linked, ['sso' => $this->clock->now, 'sub' => self::JO], 'entity.node.canonical', FALSE);
    $this->assertSame(403, $event->getResponse()->getStatusCode());

    $other = $this->createUser([], 'local');
    $this->assertNull($this->guard($other, NULL, 'entity.node.canonical', FALSE)->getResponse());
    $this->assertNull($this->guard($other, NULL)->getResponse(), 'Unlinked accounts are left alone.');
  }

  /**
   * One-time login routes and hub sign-in routes.
   */
  public function testRoutes(): void {
    $this->assertNull($this->guard($this->linked, NULL, 'user.reset.login')->getResponse(), 'Break-glass is marked there.');
    $event = $this->guard($this->linked, NULL, 'useraccesshub.sso_start');
    $this->assertNull($event->getResponse(), 'Starting a hub login goes on, logged out.');
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
  }

  /**
   * The login form refuses a password for linked accounts.
   */
  public function testLoginForm(): void {
    foreach (['Jo', 'jo@example.com'] as $name) {
      $form_state = (new FormState())->setValues(['name' => $name, 'pass' => 'anything']);
      $this->container->get('form_builder')->submitForm(UserLoginForm::class, $form_state);
      $this->assertStringContainsString('logs in through User Access Hub', (string) ($form_state->getErrors()['name'] ?? ''), $name);
    }
    $form_state = (new FormState())->setValues(['name' => 'admin', 'pass' => 'wrong']);
    $this->container->get('form_builder')->submitForm(UserLoginForm::class, $form_state);
    $this->assertStringNotContainsString('User Access Hub', (string) ($form_state->getErrors()['name'] ?? ''));
  }

  /**
   * No one-time login links by email for linked accounts.
   */
  public function testMail(): void {
    $mail = $this->container->get('plugin.manager.mail');
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $mail->mail('user', 'password_reset', 'jo@example.com', 'en', ['account' => $this->linked]);
    $mail->mail('user', 'status_activated', 'jo@example.com', 'en', ['account' => $this->linked]);
    $this->assertCount(0, $this->getMails());
    $admin = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'admin']);
    $mail->mail('user', 'password_reset', 'admin@example.com', 'en', ['account' => reset($admin)]);
    $this->assertCount(1, $this->getMails(), 'Other accounts still get theirs.');
  }

  /**
   * Runs the guard for a request by an account.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account the request is authenticated as.
   * @param mixed $mark
   *   The session's mark.
   * @param string $route
   *   The route.
   * @param bool $session
   *   Whether the account came from the session.
   */
  private function guard(UserInterface $account, $mark, string $route = 'entity.node.canonical', bool $session = TRUE): RequestEvent {
    $this->container->get('current_user')->setAccount($account);
    $request = Request::create('/node/1');
    $request->attributes->set('_route', $route);
    $storage = new Session(new MockArraySessionStorage());
    if ($session) {
      $storage->set('uid', (int) $account->id());
    }
    if ($mark !== NULL) {
      $storage->set(SignIn::SESSION_KEY, $mark);
    }
    $request->setSession($storage);
    $this->container->get('request_stack')->push($request);
    // Drupal 9.0's SessionManager::destroy() calls session_destroy() even
    // on the command line; give it a PHP session to destroy (no cookies, no
    // headers).
    if (version_compare(\Drupal::VERSION, '9.1', '<') && session_status() === PHP_SESSION_NONE) {
      ini_set('session.use_cookies', '0');
      ini_set('session.cache_limiter', '');
      session_start();
    }
    $event = new RequestEvent($this->container->get('http_kernel'), $request, constant(HttpKernelInterface::class . (defined(HttpKernelInterface::class . '::MAIN_REQUEST') ? '::MAIN_REQUEST' : '::MASTER_REQUEST')));
    $guard = new SessionGuard(
      $this->container->get('current_user'),
      $this->container->get('useraccesshub.accounts'),
      $this->container->get('config.factory'),
      $this->container->get('useraccesshub.sessions'),
      $this->clock,
      new NullLogger(),
      $this->container->get('useraccesshub.logouts'),
    );
    $guard->onRequest($event);
    return $event;
  }

}
