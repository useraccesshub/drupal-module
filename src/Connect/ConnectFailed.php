<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Connect;

/**
 * Connecting didn't finish; the message is for the admin.
 */
final class ConnectFailed extends \RuntimeException {

  /**
   * Builds the exception.
   *
   * @param string $reason
   *   One of: expired, declined, invalid, unreachable, refused.
   * @param string $message
   *   What to tell the admin.
   */
  public function __construct(public readonly string $reason, string $message) {
    parent::__construct($message);
  }

}
