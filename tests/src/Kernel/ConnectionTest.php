<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Hook\Requirements;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Where the hub is, from config and settings.php constants.
 *
 * @group useraccesshub
 */
#[CoversClass(Connection::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class ConnectionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['useraccesshub']);
  }

  /**
   * A fresh install talks to production and isn't connected.
   */
  public function testProductionDefaults(): void {
    $connection = $this->container->get('useraccesshub.connection');
    $this->assertFalse($connection->isConnected());
    $this->assertNull($connection->siteId());
    $this->assertTrue($connection->isProductionHub());
    $this->assertSame('https://api.useraccesshub.com', $connection->issuer());
    $this->assertSame('https://keys.useraccesshub.com/v1/keys.json', $connection->keysUrl());
    $this->assertSame('https://www.useraccesshub.com', $connection->wwwUrl());
  }

  /**
   * The values recorded at connect are used, and a bad site ID isn't.
   */
  public function testRecorded(): void {
    $config = $this->config('useraccesshub.settings');
    $config->set('site_id', 'uahs_' . str_repeat('A', 26))
      ->set('issuer', 'https://api.useraccesshub.com/')
      ->set('keys_url', 'https://keys.example.com/keys.json')
      ->save();
    $connection = new Connection($this->container->get('config.factory'));
    $this->assertSame('uahs_' . str_repeat('A', 26), $connection->siteId());
    $this->assertTrue($connection->isConnected());
    $this->assertSame('https://api.useraccesshub.com', $connection->issuer());
    $this->assertSame('https://keys.example.com/keys.json', $connection->keysUrl());

    foreach (['uaha_' . str_repeat('A', 26), 'uahs_short', '42'] as $bad) {
      $config->set('site_id', $bad)->save();
      $this->assertNull($connection->siteId(), $bad);
    }
  }

  /**
   * UAH_HUB_URL points everything at a non-production hub.
   */
  public function testNonProductionHub(): void {
    $connection = new Connection($this->container->get('config.factory'), ['hub' => 'https://api.useraccesshub.com.ddev.site']);
    $this->assertFalse($connection->isProductionHub());
    $this->assertSame('https://api.useraccesshub.com.ddev.site', $connection->issuer());
    $this->assertSame('https://api.useraccesshub.com.ddev.site/v1/hub/keys', $connection->keysUrl());
    $this->assertSame('https://useraccesshub.com.ddev.site', $connection->wwwUrl());

    $explicit = new Connection($this->container->get('config.factory'), [
      'hub' => 'https://hub.test',
      'keys' => 'https://hub.test/keys.json',
      'www' => 'https://www.hub.test',
    ]);
    $this->assertSame('https://hub.test/keys.json', $explicit->keysUrl());
    $this->assertSame('https://www.hub.test', $explicit->wwwUrl());
  }

  /**
   * The status report warns about a non-production hub.
   */
  public function testRequirementsWarning(): void {
    $this->assertArrayNotHasKey('useraccesshub_hub', Requirements::check(TRUE));
    $this->container->set('useraccesshub.connection', new Connection($this->container->get('config.factory'), ['hub' => 'https://hub.test']));
    $requirements = Requirements::check(TRUE);
    $this->assertSame(Requirements::severity('Warning'), $requirements['useraccesshub_hub']['severity']);
    $this->assertSame('https://hub.test', $requirements['useraccesshub_hub']['value']);
    $this->assertSame(Requirements::severity('OK'), $requirements['useraccesshub_openssl']['severity']);
  }

  /**
   * The config matches its schema.
   */
  public function testSchema(): void {
    $this->config('useraccesshub.settings')->set('site_id', 'uahs_' . str_repeat('b', 26))->save();
    // KernelTestBase checks config against its schema on every save.
    $this->addToAssertionCount(1);
  }

}
