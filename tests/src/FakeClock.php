<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub;

use Drupal\useraccesshub\ClockInterface;

/**
 * A clock the test sets.
 */
final class FakeClock implements ClockInterface {

  /**
   * The time, in seconds since the epoch.
   *
   * @var int
   */
  public $now;

  /**
   * Builds the clock.
   *
   * @param int $now
   *   Seconds since the epoch.
   */
  public function __construct(int $now = 1800000000) {
    $this->now = $now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->now;
  }

}
