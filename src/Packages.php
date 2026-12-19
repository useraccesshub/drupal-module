<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * The package report (sso-protocol.md §10): core, modules and themes.
 */
final class Packages {

  /**
   * Where Drupal 7 core keeps its modules, themes and profiles.
   */
  const CORE_PATH = '#^(modules|themes)/|^profiles/(minimal|standard|testing)/#';

  /**
   * The report for this site.
   *
   * @return array<int, array{name: string, type: string, version: string|null, custom: bool, includes: string[]}>
   *   Packages, core first, then by name.
   */
  public function report(): array {
    $extensions = ['module' => [], 'theme' => []];
    foreach (system_list('module_enabled') as $name => $module) {
      $extensions['module'][$name] = ['info' => $module->info, 'path' => dirname($module->filename)];
    }
    foreach (list_themes() as $name => $theme) {
      if ($theme->status) {
        $extensions['theme'][$name] = ['info' => $theme->info, 'path' => dirname($theme->filename)];
      }
    }
    return self::group($extensions, VERSION);
  }

  /**
   * Groups extensions into packages.
   *
   * @param array<string, array<string, array{info: array<string, mixed>, path: string}>> $extensions
   *   Per type (module, theme), per machine name: the info file and path.
   * @param string $coreVersion
   *   Drupal's version.
   *
   * @return array<int, array{name: string, type: string, version: string|null, custom: bool, includes: string[]}>
   *   Packages, core first, then by name.
   */
  public static function group(array $extensions, string $coreVersion): array {
    $packages = [];
    foreach ($extensions as $type => $byName) {
      foreach ($byName as $name => $extension) {
        $name = (string) $name;
        $info = $extension['info'];
        $project = is_string($info['project'] ?? NULL) && $info['project'] !== '' ? $info['project'] : NULL;
        if ($project === 'drupal' || preg_match(self::CORE_PATH, $extension['path'] . '/')) {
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
