<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Traits;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A clock tests can move.
 */
final class FakeTime implements TimeInterface {

  /**
   * Builds the clock.
   *
   * @param int $now
   *   Seconds since the epoch.
   */
  public function __construct(public int $now = 1_800_000_000) {}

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
