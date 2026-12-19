<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * The module's variables: settings and state.
 *
 * Drupal 7 keeps both in the variable table. Every name starts with
 * useraccesshub_, so uninstalling removes them all.
 */
final class Settings {

  /**
   * The settings whose changes are logged, with their names.
   */
  const LOGGED = [
    'roles' => 'Managed roles',
    'session_lifetime' => 'Longest login session (seconds)',
    'redirect' => 'After logging in, go to',
    'issuer' => 'Issuer',
    'keys_url' => 'Keys URL',
  ];

  /**
   * The values settings have before they're set.
   */
  const DEFAULTS = [
    'session_lifetime' => 43200,
    'redirect' => '/user',
  ];

  /**
   * The prefix of every variable.
   */
  const PREFIX = 'useraccesshub_';

  /**
   * A variable.
   *
   * @param string $name
   *   Its name, without the prefix.
   * @param mixed $default
   *   The value when it isn't set.
   *
   * @return mixed
   *   The value.
   */
  public function get(string $name, $default = NULL) {
    return variable_get(self::PREFIX . $name, $default);
  }

  /**
   * A string variable, trimmed; '' when it isn't a string.
   */
  public function string(string $name): string {
    $value = $this->get($name, '');
    return is_string($value) ? trim($value) : '';
  }

  /**
   * Sets a variable.
   *
   * @param string $name
   *   Its name, without the prefix.
   * @param mixed $value
   *   The value.
   */
  public function set(string $name, $value) {
    if (isset(self::LOGGED[$name])) {
      $old = self::show($this->get($name, self::DEFAULTS[$name] ?? NULL));
      $new = self::show($value);
      if ($old !== $new) {
        watchdog('useraccesshub', 'Changed "@setting" from @old to @new.', [
          '@setting' => self::LOGGED[$name],
          '@old' => $old,
          '@new' => $new,
        ], WATCHDOG_NOTICE);
      }
    }
    variable_set(self::PREFIX . $name, $value);
  }

  /**
   * A setting's value, for the log.
   *
   * @param mixed $value
   *   The setting's value.
   */
  private static function show($value): string {
    if (is_array($value)) {
      $value = implode(', ', array_map('strval', $value));
    }
    $value = (string) $value;
    return $value === '' ? '(none)' : $value;
  }

  /**
   * Deletes variables.
   *
   * @param string[] $names
   *   Their names, without the prefix.
   */
  public function delete(array $names) {
    foreach ($names as $name) {
      variable_del(self::PREFIX . $name);
    }
  }

}
