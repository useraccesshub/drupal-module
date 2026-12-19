<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Core's REQUEST_TIME and PHP's time().
 */
final class SystemClock implements ClockInterface {

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    return (int) REQUEST_TIME;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return time();
  }

}
