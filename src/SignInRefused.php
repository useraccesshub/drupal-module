<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * A login through the hub was refused; the message is for the person.
 */
final class SignInRefused extends \RuntimeException {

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
   *   One of: invalid, expired, not_connected, unregistered, conflict,
   *   removed, blocked.
   * @param string $message
   *   What to tell the person on the login page.
   */
  public function __construct(string $reason, string $message) {
    $this->reason = $reason;
    parent::__construct($message);
  }

}
