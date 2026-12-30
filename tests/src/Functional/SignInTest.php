<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Functional;

use Drupal\Core\Url;
use Drupal\Tests\useraccesshub\Traits\FakeHub;
use Drupal\useraccesshub\SignIn;
use Drupal\user\OneTimeAuthentication;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Logging in through the hub, over HTTP, with the fake hub.
 *
 * @group useraccesshub
 */
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class SignInTest extends HubTestBase {

  private const JO = 'uahu_01jzzzzzzzzzzzzzzzzzzzzzjo';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->connect();
  }

  /**
   * The button, the hub's POST, the account, its form; replays refused.
   */
  public function testLogin(): void {
    $this->drupalGet('user/login');
    $this->assertSession()->linkExists('Log in with User Access Hub');

    [$state, $nonce] = $this->start('/user');
    $token = $this->hub->sso($this->origin(), self::SITE, $nonce, $this->jo());
    $this->post($state, $token);
    $this->assertSession()->addressEquals('user/' . $this->account()->id());
    $this->assertSession()->pageTextContains('Jo Bloggs');

    $account = $this->account();
    $this->assertTrue($account->hasRole('editor'));
    $this->assertFalse($account->hasRole('support'), 'Only managed roles.');
    $this->drupalGet('user/' . $account->id() . '/edit');
    $this->assertSession()->pageTextContains('This account logs in through User Access Hub.');
    $this->assertSession()->fieldNotExists('pass[pass1]');
    $this->assertContains('Logged in Jo Bloggs (uid ' . $account->id() . ') through User Access Hub.', $this->logged());

    // The same token in a new attempt, which has a new nonce.
    $this->drupalLogout();
    [$state] = $this->start('/user');
    $this->post($state, $token);
    $this->assertSession()->pageTextContains("You weren't logged in.");
    $this->assertStringContainsString("Refused a login from User Access Hub (claim_mismatch): The token's nonce doesn't match.", implode("\n", $this->logged()));
  }

  /**
   * A token not signed by the hub, or without the start's cookie.
   */
  public function testRefused(): void {
    [$state, $nonce] = $this->start('/user');
    $this->post($state, (new FakeHub())->sso($this->origin(), self::SITE, $nonce, $this->jo()));
    $this->assertSession()->pageTextContains("You weren't logged in. The login from User Access Hub couldn't be checked.");

    [$state, $nonce] = $this->start('/user');
    $jar = $this->browser()->getCookieJar();
    $jar->expire(SignIn::COOKIE, SignIn::SSO_PATH);
    $jar->expire(SignIn::COOKIE, '/');
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, $this->jo()), FALSE);
    $this->assertSession()->pageTextContains('The login took too long, or was started in another browser.');
  }

  /**
   * Linked accounts: no password login; break-glass for an hour; expiry.
   */
  public function testSessions(): void {
    [$state, $nonce] = $this->start('/user');
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, $this->jo()));
    // Setting a password ends the account's other sessions on later cores;
    // Drupal 10's don't, so the browser starts afresh either way.
    $account = $this->account();
    $account->setPassword('known-password')->save();
    $this->getSession()->reset();

    $this->drupalGet('user/login');
    $this->submitForm(['name' => 'Jo Bloggs', 'pass' => 'known-password'], 'Log in');
    $this->assertSession()->pageTextContains('This account logs in through User Access Hub.');

    // A one-time login link (drush uli) works, for an hour.
    $this->drupalGet($this->oneTimeLoginUrl($account));
    $this->assertSession()->addressMatches('#/user/' . $account->id() . '/edit#');
    $this->assertStringContainsString('Break-glass login: Jo Bloggs', implode("\n", $this->logged()));
    $this->ageSession((int) $account->id(), 'break_glass', 3601);
    $this->drupalGet('user/' . $account->id());
    $this->assertSession()->pageTextContains('Your one-time login session ended after an hour.');
    $this->assertSession()->addressMatches('#/user/login#');

    // A hub session ends after the Login tab's longest session.
    [$state, $nonce] = $this->start('/user');
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, ['version' => 2] + $this->jo()));
    $this->ageSession((int) $account->id(), 'sso', 43201);
    $this->drupalGet('user/' . $account->id());
    $this->assertSession()->pageTextContains('Your login session ended. Log in with User Access Hub again.');
  }

  /**
   * An emergency stop logs people out, but not of break-glass.
   */
  public function testLogout(): void {
    $now = time();
    [$state, $nonce] = $this->start('/user');
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, ['iat' => $now - 10, 'exp' => $now + 50] + $this->jo()));
    $account = $this->account();
    $this->assertSession()->addressEquals('user/' . $account->id());

    $this->assertSame(['ended' => 1], $this->sendLogout($now - 5));
    $this->drupalGet('user/' . $account->id() . '/edit');
    $this->assertSession()->pageTextContains('Access denied');
    $this->assertSame(['ended' => 0], $this->sendLogout($now - 5), 'Sent again.');
    $this->assertStringContainsString('User Access Hub logged everyone out', implode("\n", $this->logged()));

    // A token from before it is refused; a later one works, and the same
    // message arriving late leaves it alone.
    [$state, $nonce] = $this->start('/user');
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, ['iat' => $now - 5, 'exp' => $now + 50] + $this->jo()));
    $this->assertSession()->pageTextContains('Everyone was logged out of this site while you were logging in. Try again.');
    [$state, $nonce] = $this->start('/user');
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, ['iat' => $now - 4, 'exp' => $now + 50] + $this->jo()));
    $this->assertSession()->addressEquals('user/' . $account->id());
    $this->assertSame(['ended' => 0], $this->sendLogout($now - 5));
    $this->drupalGet('user/' . $account->id() . '/edit');
    $this->assertSession()->pageTextContains('This account logs in through User Access Hub.');

    // A stop the site wasn't told about: the next login ends the old one,
    // in the same browser, and starts its own.
    [$state, $nonce] = $this->startLoggedIn($account);
    $claims = ['logout_before' => $now - 1, 'iat' => $now, 'exp' => $now + 60];
    $this->post($state, $this->hub->sso($this->origin(), self::SITE, $nonce, $claims + $this->jo()));
    $this->assertSession()->addressEquals('user/' . $account->id());
    $this->assertSame(1, $this->countSessions((int) $account->id()));

    // Break-glass goes on working. (Its link depends on the last login.)
    $this->drupalLogout();
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $account = $this->account();
    $this->drupalGet($this->oneTimeLoginUrl($account));
    $this->assertSame(['ended' => 0], $this->sendLogout(time()));
    $this->drupalGet('user/' . $account->id() . '/edit');
    $this->assertSession()->pageTextContains('This account logs in through User Access Hub.');
    $this->assertTrue($account->isActive());
  }

  /**
   * Starts a login elsewhere while this browser is still logged in.
   *
   * Someone already logged in is sent on by /spoke/login, so the start is
   * made without their session.
   *
   * @return array{0: string, 1: string}
   *   The state and nonce sent to the hub.
   */
  private function startLoggedIn(UserInterface $account): array {
    $this->assertSame(1, $this->countSessions((int) $account->id()));
    $name = $this->getSessionName();
    $value = (string) $this->getSession()->getCookie($name);
    $this->getSession()->setCookie($name, NULL);
    $started = $this->start('/user');
    $this->getSession()->setCookie($name, $value);
    return $started;
  }

  /**
   * How many sessions an account has.
   */
  private function countSessions(int $uid): int {
    return (int) $this->container->get('database')->select('sessions', 's')->condition('uid', $uid)->countQuery()->execute()->fetchField();
  }

  /**
   * The hub's logout message.
   *
   * @return array<string, mixed>
   *   The answer.
   */
  private function sendLogout(int $before): array {
    $body = (string) json_encode(['before' => $before]);
    $url = $this->buildUrl('spoke/api/logout');
    $path = (string) parse_url($url, PHP_URL_PATH);
    $response = $this->getHttpClient()->request('POST', $url, [
      'headers' => [
        'Authorization' => $this->hub->authorization('logout', $this->origin(), self::SITE, $path, $body),
        'Content-Type' => 'application/json',
      ],
      'body' => $body,
      'http_errors' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    return json_decode((string) $response->getBody(), TRUE);
  }

  /**
   * Starts a login at /spoke/login; returns the state and nonce.
   *
   * @return array{0: string, 1: string}
   *   The state and nonce sent to the hub.
   */
  private function start(string $returnTo): array {
    $this->followRedirects(FALSE);
    $this->drupalGet('spoke/login', ['query' => ['return_to' => $returnTo]]);
    $query = $this->locationQuery(FakeHub::WWW . '/sso?');
    $this->assertSame(self::SITE, $query['site']);
    $this->assertSame($returnTo, $query['return_to']);
    $cookie = strtolower((string) $this->getSession()->getResponseHeader('Set-Cookie'));
    $this->assertStringContainsString(strtolower(SignIn::COOKIE . '=' . $query['state']), $cookie);
    foreach (['secure', 'httponly', 'samesite=none', 'path=/spoke/sso'] as $attribute) {
      $this->assertStringContainsString($attribute, $cookie);
    }
    $this->followRedirects(TRUE);
    return [$query['state'], $query['nonce']];
  }

  /**
   * Posts the hub's form to /spoke/sso, as the browser does.
   *
   * The state cookie is Secure, and tests run over HTTP, so it's set here
   * as the browser would send it.
   */
  private function post(string $state, string $token, bool $cookie = TRUE): void {
    if ($cookie) {
      $this->getSession()->setCookie(SignIn::COOKIE, $state);
    }
    $this->browser()->request('POST', $this->buildUrl('spoke/sso'), ['state' => $state, 'token' => $token]);
  }

  /**
   * Jo, as the hub describes them.
   *
   * @return array<string, mixed>
   *   The claims.
   */
  private function jo(): array {
    return [
      'sub' => self::JO,
      'email' => 'jo@example.com',
      'name' => 'Jo Bloggs',
      'roles' => ['editor', 'support'],
      'version' => 1,
    ];
  }

  /**
   * A one-time login link that logs in straight away, as drush uli makes.
   */
  private function oneTimeLoginUrl(UserInterface $account): string {
    // OneTimeAuthentication replaces user_pass_reset_url() from Drupal 11.4.
    if (class_exists(OneTimeAuthentication::class)) {
      return $this->container->get(OneTimeAuthentication::class)->generateOneTimeLoginUrl($account, [], TRUE)->toString();
    }
    // Stamped now: user_pass_reset_url() uses this process's request time,
    // which is older than the hub login, and Drupal 10 refuses links from
    // before the last login.
    $timestamp = time();
    return Url::fromRoute('user.reset.login', [
      'uid' => $account->id(),
      'timestamp' => $timestamp,
      // @phpstan-ignore function.deprecated (Drupal 10.0 to 11.3.)
      'hash' => user_pass_rehash($account, $timestamp),
    ], ['absolute' => TRUE])->toString();
  }

  /**
   * Jo's account.
   */
  private function account(): UserInterface {
    $account = $this->container->get('useraccesshub.accounts')->find(self::JO);
    $this->assertInstanceOf(UserInterface::class, $account);
    return $account;
  }

  /**
   * Makes the hub's mark on an account's sessions older.
   */
  private function ageSession(int $uid, string $mark, int $seconds): void {
    $database = $this->container->get('database');
    foreach ($database->select('sessions', 's')->fields('s', ['sid', 'session'])->condition('uid', $uid)->execute() ?? [] as $row) {
      $session = (string) preg_replace_callback('/s:' . strlen($mark) . ':"' . $mark . '";i:(\d+);/', fn (array $m): string => 's:' . strlen($mark) . ':"' . $mark . '";i:' . ((int) $m[1] - $seconds) . ';', (string) $row->session);
      $database->update('sessions')->fields(['session' => $session])->condition('sid', $row->sid)->execute();
    }
  }

}
