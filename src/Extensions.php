<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;

/**
 * Installed modules and themes: info and paths, on any Drupal 8 core.
 *
 * Drupal 8.6 added the extension.list.module and extension.list.theme
 * services; before them, system_get_info() and drupal_get_path().
 */
final class Extensions {

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  private $moduleHandler;

  /**
   * The theme handler.
   *
   * @var \Drupal\Core\Extension\ThemeHandlerInterface
   */
  private $themeHandler;

  /**
   * Core's module list, if any.
   *
   * @var \Drupal\Core\Extension\ModuleExtensionList|null
   */
  private $moduleList;

  /**
   * Core's theme list, if any.
   *
   * @var \Drupal\Core\Extension\ThemeExtensionList|null
   */
  private $themeList;

  /**
   * Builds the service.
   *
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Extension\ThemeHandlerInterface $themeHandler
   *   The theme handler.
   * @param \Drupal\Core\Extension\ModuleExtensionList|null $moduleList
   *   Core's module list, from Drupal 8.6.
   * @param \Drupal\Core\Extension\ThemeExtensionList|null $themeList
   *   Core's theme list, from Drupal 8.6.
   */
  public function __construct(ModuleHandlerInterface $moduleHandler, ThemeHandlerInterface $themeHandler, $moduleList = NULL, $themeList = NULL) {
    $this->moduleHandler = $moduleHandler;
    $this->themeHandler = $themeHandler;
    $this->moduleList = $moduleList;
    $this->themeList = $themeList;
  }

  /**
   * The installed modules or themes, with their info and paths.
   *
   * @param string $type
   *   Module or theme.
   *
   * @return array<string, array{info: array<string, mixed>, path: string}>
   *   By name.
   */
  public function installed(string $type): array {
    $names = $type === 'module' ? array_keys($this->moduleHandler->getModuleList()) : array_keys($this->themeHandler->listInfo());
    $list = $type === 'module' ? $this->moduleList : $this->themeList;
    // @phpstan-ignore function.deprecated (Drupal 8.0 to 8.5 have no lists.)
    $infos = $list !== NULL ? $list->getAllInstalledInfo() : system_get_info($type);
    $installed = [];
    foreach ($names as $name) {
      $installed[$name] = [
        'info' => isset($infos[$name]) && is_array($infos[$name]) ? $infos[$name] : [],
        // @phpstan-ignore function.deprecated (Drupal 8.0 to 8.5 have no lists.)
        'path' => $list !== NULL ? $list->getPath($name) : drupal_get_path($type, $name),
      ];
    }
    return $installed;
  }

  /**
   * A module's info, from its info file.
   *
   * @return array<string, mixed>
   *   The info; empty if the module isn't installed.
   */
  public function moduleInfo(string $name): array {
    if ($this->moduleList !== NULL) {
      return $this->moduleList->getExtensionInfo($name);
    }
    // @phpstan-ignore function.deprecated (Drupal 8.0 to 8.5 have no lists.)
    $info = system_get_info('module', $name);
    return is_array($info) ? $info : [];
  }

}
