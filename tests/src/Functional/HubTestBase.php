<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\useraccesshub\Traits\FakeHub;
use Drupal\user\Entity\Role;

/**
 * A site pointed at the fake hub, over real HTTP.
 *
 * The site under test answers the browser; useraccesshub_test answers the
 * requests the site makes to the hub, from what FakeHub puts in state.
 */
abstract class HubTestBase extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['useraccesshub', 'useraccesshub_test', 'dblog'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  protected const SITE = 'uahs_01jzzzzzzzzzzzzzzzzzzzzzzz';

  /**
   * The fake hub.
   *
   * @var \Drupal\Tests\useraccesshub\Traits\FakeHub
   */
  protected $hub;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Point the site, and this test, at the fake hub.
    $settings = $this->siteDirectory . '/settings.php';
    chmod($settings, 0666);
    file_put_contents($settings, "\ndefine('UAH_HUB_URL', '" . FakeHub::HUB . "');\ndefine('UAH_WWW_URL', '" . FakeHub::WWW . "');\n", FILE_APPEND);
    foreach (['UAH_HUB_URL' => FakeHub::HUB, 'UAH_WWW_URL' => FakeHub::WWW] as $constant => $value) {
      if (!defined($constant)) {
        define($constant, $value);
      }
    }
    $this->rebuildContainer();
    $this->hub = new FakeHub();
    $this->hub->install($this->container->get('state'));
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    Role::create(['id' => 'support', 'label' => 'Support'])->save();
    $this->config('useraccesshub.settings')->set('roles', ['editor'])->save();
  }

  /**
   * Connects the site as if through the button, without the browser.
   */
  protected function connect(): void {
    $this->config('useraccesshub.settings')
      ->set('site_id', self::SITE)
      ->set('issuer', FakeHub::HUB)
      ->set('keys_url', FakeHub::HUB . '/v1/hub/keys')
      ->save();
    $this->container->get('useraccesshub.origins')->add($this->origin());
  }

  /**
   * This site's address, as it sees itself.
   */
  protected function origin(): string {
    $url = parse_url($this->baseUrl);
    return $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
  }

  /**
   * Whether the browser follows redirects.
   *
   * Also the meta refresh in a redirect's body, which the test browser
   * follows on its own.
   */
  protected function followRedirects(bool $follow): void {
    $this->browser()->followRedirects($follow);
    $this->maximumMetaRefreshCount = $follow ? NULL : 0;
  }

  /**
   * The test browser.
   *
   * DrupalTestBrowser from Drupal 9.1, Goutte's client before it: an
   * AbstractBrowser on Symfony 4.3 and later, a Client on Symfony 3.4.
   *
   * @return \Symfony\Component\BrowserKit\AbstractBrowser|\Symfony\Component\BrowserKit\Client
   *   The browser.
   */
  protected function browser() {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $browser = $driver->getClient();
    $this->assertTrue(method_exists($browser, 'getCookieJar'));
    return $browser;
  }

  /**
   * The query of the last response's Location.
   *
   * @return array<string, string>
   *   The query.
   */
  protected function locationQuery(string $startsWith): array {
    $location = (string) $this->getSession()->getResponseHeader('Location');
    $this->assertStringStartsWith($startsWith, $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    /** @var array<string, string> $query */
    return $query;
  }

  /**
   * The messages logged with type useraccesshub, oldest first.
   *
   * @return list<string>
   *   The messages, placeholders filled in.
   */
  protected function logged(): array {
    $rows = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'useraccesshub')
      ->orderBy('wid')
      ->execute();
    $messages = [];
    foreach ($rows ?? [] as $row) {
      $variables = unserialize((string) $row->variables, ['allowed_classes' => FALSE]);
      $messages[] = strtr((string) $row->message, is_array($variables) ? array_map('strval', $variables) : []);
    }
    return $messages;
  }

}
