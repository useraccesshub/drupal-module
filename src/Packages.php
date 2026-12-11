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

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ModuleExtensionList $moduleList,
    private readonly ThemeHandlerInterface $themeHandler,
    private readonly ThemeExtensionList $themeList,
  ) {}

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
    foreach ($installed as $type => [$list, $names]) {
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
        if ($project === 'drupal' || str_starts_with($extension['path'], 'core/')) {
          $packages['core'] ??= [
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
        $packages[$key] ??= [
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
    $order = fn (array $p): array => [$p['type'] !== 'core', $p['name'], $p['type']];
    uasort($packages, fn (array $a, array $b): int => $order($a) <=> $order($b));
    return array_values($packages);
  }

}
