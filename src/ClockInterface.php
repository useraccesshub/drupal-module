<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * The time, so tests can set it.
 */
interface ClockInterface {

  /**
   * When the current request started, in seconds since the epoch.
   *
   * @return int
   *   The time.
   */
  public function getRequestTime();

  /**
   * The time now, in seconds since the epoch.
   *
   * @return int
   *   The time.
   */
  public function getCurrentTime();

}
