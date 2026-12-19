<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Traits;

/**
 * Tables older cores need installed in kernel tests.
 *
 * Before Drupal 10.1, users and batches took their IDs from the sequences
 * table, and Drupal 9 doesn't create key_value_expire on demand. Whichever
 * of them this core's system module still defines is installed.
 */
trait LegacySchema {

  /**
   * Installs the tables this core still needs.
   */
  protected function installLegacySchema(): void {
    \Drupal::moduleHandler()->loadInclude('system', 'install');
    $schema = function_exists('system_schema') ? system_schema() : [];
    $tables = array_values(array_intersect(['sequences', 'key_value_expire'], array_keys($schema)));
    if ($tables !== []) {
      $this->installSchema('system', $tables);
    }
  }

}
