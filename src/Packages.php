<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeExtensionList;
use Drupal\Core\Extension\ThemeHandlerInterface;

/**
 * The site's packages, for the hub's update reporting (sso-protocol.md §10).
 *
 * Installed modules and themes, grouped under their drupal.org project as
 * the Update module does: one entry per project with the machine names it
 * includes. Extensions with no project key (custom code) are reported one
 * by one and marked custom. Core is one entry of type core. Only names,
 * types and versions are sent: update information comes from the hub.
 */
final class Packages {

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  private $moduleHandler;

  /**
   * The module list.
   *
   * @var \Drupal\Core\Extension\ModuleExtensionList
   */
  private $moduleList;

  /**
   * The theme handler.
   *
   * @var \Drupal\Core\Extension\ThemeHandlerInterface
   */
  private $themeHandler;

  /**
   * The theme list.
   *
   * @var \Drupal\Core\Extension\ThemeExtensionList
   */
  private $themeList;

  public function __construct(ModuleHandlerInterface $moduleHandler, ModuleExtensionList $moduleList, ThemeHandlerInterface $themeHandler, ThemeExtensionList $themeList) {
    $this->moduleHandler = $moduleHandler;
    $this->moduleList = $moduleList;
    $this->themeHandler = $themeHandler;
    $this->themeList = $themeList;
  }

  /**
   * The report for this site.
   *
   * @return list<array{name: string, type: string, version: string|null, custom: bool, includes: list<string>}>
   *   Packages, core first, then by name.
   */
  public function report(): array {
    $extensions = [];
    $installed = [
      'module' => [$this->moduleList, array_keys($this->moduleHandler->getModuleList())],
      'theme' => [$this->themeList, array_keys($this->themeHandler->listInfo())],
    ];
    foreach ($installed as $type => list($list, $names)) {
      $infos = $list->getAllInstalledInfo();
      foreach ($names as $name) {
        $name = (string) $name;
        $extensions[$type][$name] = [
          'info' => $infos[$name] ?? [],
          'path' => $list->getPath($name),
        ];
      }
    }
    return self::group($extensions, \Drupal::VERSION);
  }

  /**
   * Groups extensions into packages.
   *
   * @param array<string, array<string, array{info: array<string, mixed>, path: string}>> $extensions
   *   Per type (module, theme), per machine name: the info file and path.
   * @param string $coreVersion
   *   Drupal's version.
   *
   * @return list<array{name: string, type: string, version: string|null, custom: bool, includes: list<string>}>
   *   Packages, core first, then by name.
   */
  public static function group(array $extensions, string $coreVersion): array {
    $packages = [];
    foreach ($extensions as $type => $byName) {
      foreach ($byName as $name => $extension) {
        $name = (string) $name;
        $info = $extension['info'];
        $project = is_string($info['project'] ?? NULL) && $info['project'] !== '' ? $info['project'] : NULL;
        if ($project === 'drupal' || strncmp($extension['path'], 'core/', strlen('core/')) === 0) {
          $packages['core'] = $packages['core'] ?? [
            'name' => 'drupal',
            'type' => 'core',
            'version' => $coreVersion,
            'custom' => FALSE,
            'includes' => [],
          ];
          $packages['core']['includes'][] = $name;
          continue;
        }
        $version = is_string($info['version'] ?? NULL) && $info['version'] !== '' ? $info['version'] : NULL;
        $key = $project !== NULL ? "$type:$project" : "custom:$type:$name";
        $packages[$key] = $packages[$key] ?? [
          'name' => $project ?? $name,
          'type' => $type,
          'version' => $version,
          'custom' => $project === NULL,
          'includes' => [],
        ];
        $packages[$key]['includes'][] = $name;
      }
    }
    foreach ($packages as &$package) {
      sort($package['includes']);
    }
    unset($package);
    $order = function (array $p): array {
      return [$p['type'] !== 'core', $p['name'], $p['type']];
    };
    uasort($packages, function (array $a, array $b) use ($order): int {
        return $order($a) <=> $order($b);
    });
    return array_values($packages);
  }

}
