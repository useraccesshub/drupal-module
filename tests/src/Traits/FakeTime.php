<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Traits;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A clock tests can move.
 */
final class FakeTime implements TimeInterface {

  /**
   * Seconds since the epoch.
   *
   * @var int
   */
  public $now = 1800000000;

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
  public function getRequestTime(): int {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return $this->now;
  }

}
