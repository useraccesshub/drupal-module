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
    variable_set(self::PREFIX . $name, $value);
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
