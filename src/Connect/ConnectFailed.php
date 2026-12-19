<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Connect;

/**
 * Connecting didn't finish; the message is for the admin.
 */
final class ConnectFailed extends \RuntimeException {

  /**
   * The reason.
   *
   * @var string
   */
  public $reason;

  /**
   * Builds the exception.
   *
   * @param string $reason
   *   One of: expired, declined, invalid, unreachable, refused.
   * @param string $message
   *   What to tell the admin.
   */
  public function __construct(string $reason, string $message) {
    $this->reason = $reason;
    parent::__construct($message);
  }

}
