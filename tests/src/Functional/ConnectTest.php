<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Functional;

use Drupal\Tests\useraccesshub\Traits\FakeHub;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Connecting through the button, over HTTP, with the fake hub.
 *
 * @group useraccesshub
 */
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class ConnectTest extends HubTestBase {

  /**
   * Connect, approve at the hub, come back connected.
   */
  public function testConnect(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer user access hub']));
    $this->drupalGet('admin/config/people/useraccesshub');
    $this->followRedirects(FALSE);
    $this->submitForm([], 'Connect to User Access Hub');
    $query = $this->locationQuery(FakeHub::WWW . '/connect?');
    $this->assertSame($this->origin(), $query['origin']);
    $this->assertStringEndsWith('/useraccesshub/connect', $query['callback']);
    $this->assertSame('S256', $query['code_challenge_method']);
    $this->followRedirects(TRUE);

    // The Connection tab waits for approval.
    $this->drupalGet('admin/config/people/useraccesshub');
    $this->assertSession()->pageTextContains('Waiting for approval');

    // The hub approves and sends the browser back with a code.
    $state = $this->container->get('state');
    $this->hub->expectExchange($state, 'code-1', $query['code_challenge'], self::SITE);
    $this->drupalGet('useraccesshub/connect', ['query' => ['code' => 'code-1', 'state' => $query['state']]]);
    $this->assertSession()->pageTextContains("Connected. Nobody can log in through the hub until they're given access.");
    $this->assertSession()->pageTextContains(self::SITE);
    // The site fetched the fake hub's keys, and its clock agrees.
    $this->assertSession()->pageTextContains('Correct: within');
    $this->container->get('config.factory')->reset();
    $this->assertSame(self::SITE, $this->config('useraccesshub.settings')->get('site_id'));

    // What the site told the hub.
    $exchange = FakeHub::exchanges($state)[0];
    $this->assertSame('drupal', $exchange['platform']);
    $this->assertSame([['machine_name' => 'editor', 'label' => 'Editor', 'admin_level' => FALSE]], $exchange['roles']);

    // A state is used once.
    $this->drupalGet('useraccesshub/connect', ['query' => ['code' => 'code-1', 'state' => $query['state']]]);
    $this->assertSession()->pageTextContains('This connection request has expired or was started by someone else.');
  }

  /**
   * A code the hub doesn't accept leaves the site unconnected.
   */
  public function testRefused(): void {
    $this->drupalLogin($this->drupalCreateUser(['administer user access hub']));
    $this->drupalGet('admin/config/people/useraccesshub');
    $this->followRedirects(FALSE);
    $this->submitForm([], 'Connect to User Access Hub');
    $query = $this->locationQuery(FakeHub::WWW . '/connect?');
    $this->followRedirects(TRUE);
    $this->hub->expectExchange($this->container->get('state'), 'code-1', 'another-challenge', self::SITE);
    $this->drupalGet('useraccesshub/connect', ['query' => ['code' => 'code-1', 'state' => $query['state']]]);
    $this->assertSession()->pageTextContains('The connect code is wrong or was already used.');
    $this->container->get('config.factory')->reset();
    $this->assertSame('', $this->config('useraccesshub.settings')->get('site_id'));
  }

}
