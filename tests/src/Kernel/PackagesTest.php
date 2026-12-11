<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\useraccesshub\Packages;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Packages grouped by project, custom code marked.
 *
 * @group useraccesshub
 */
#[CoversClass(Packages::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class PackagesTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * Contrib grouped under its project; custom one by one; core once.
   */
  public function testGroup(): void {
    $report = Packages::group([
      'module' => [
        'node' => ['info' => ['version' => '11.5.0'], 'path' => 'core/modules/node'],
        'contrib_sub' => [
          'info' => ['project' => 'contrib', 'version' => '2.1.0'],
          'path' => 'modules/contrib/contrib/sub',
        ],
        'contrib' => ['info' => ['project' => 'contrib', 'version' => '2.1.0'], 'path' => 'modules/contrib/contrib'],
        'my_custom' => ['info' => [], 'path' => 'modules/custom/my_custom'],
      ],
      'theme' => [
        'olivero' => ['info' => [], 'path' => 'core/themes/olivero'],
        'contrib' => ['info' => ['project' => 'contrib', 'version' => '1.0.0'], 'path' => 'themes/contrib/contrib'],
      ],
    ], '11.5.0');
    $this->assertSame([
      ['drupal', 'core', '11.5.0', FALSE, ['node', 'olivero']],
      ['contrib', 'module', '2.1.0', FALSE, ['contrib', 'contrib_sub']],
      ['contrib', 'theme', '1.0.0', FALSE, ['contrib']],
      ['my_custom', 'module', NULL, TRUE, ['my_custom']],
    ], array_map(array_values(...), $report));
    $this->assertSame(['name', 'type', 'version', 'custom', 'includes'], array_keys($report[0]));
  }

  /**
   * The site's own report: installed modules and themes only.
   */
  public function testReport(): void {
    $this->container->get('theme_installer')->install(['stark']);
    $report = $this->container->get('useraccesshub.packages')->report();
    $this->assertSame('core', $report[0]['type']);
    $this->assertSame(\Drupal::VERSION, $report[0]['version']);
    foreach (['system', 'user', 'stark'] as $name) {
      $this->assertContains($name, $report[0]['includes']);
    }
    $byName = array_column($report, NULL, 'name');
    $this->assertTrue($byName['useraccesshub']['custom'], 'A checkout with no project key is custom.');
    $this->assertArrayNotHasKey('node', $byName, 'Not installed.');
  }

}
