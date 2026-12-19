<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Core's datetime.time service where there is one (Drupal 8.3), else PHP's.
 */
final class SystemClock implements ClockInterface {

  /**
   * Core's time service, if any.
   *
   * @var \Drupal\Component\Datetime\TimeInterface|null
   */
  private $time;

  /**
   * Builds the clock.
   *
   * @param \Drupal\Component\Datetime\TimeInterface|null $time
   *   Core's time service, from Drupal 8.3.
   */
  public function __construct($time = NULL) {
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    // Drupal 8.0 to 8.2 have no time service: core's REQUEST_TIME is this.
    return $this->time !== NULL ? (int) $this->time->getRequestTime() : (int) $_SERVER['REQUEST_TIME'];
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->time !== NULL ? (int) $this->time->getCurrentTime() : time();
  }

}
