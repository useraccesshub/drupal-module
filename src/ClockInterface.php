<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * The time, as core's TimeInterface (Drupal 8.3) gives it.
 *
 * The module's services take this rather than TimeInterface, which Drupal
 * 8.0 to 8.2 don't have.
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
