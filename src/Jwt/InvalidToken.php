<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Jwt;

/**
 * A JWT from the hub was refused.
 *
 * The reason is a short code for logs and for the login page's message.
 */
final class InvalidToken extends \RuntimeException {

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
   *   One of: malformed, wrong_algorithm, wrong_type, not_connected,
   *   wrong_site, wrong_issuer, wrong_audience, expired, not_yet_valid,
   *   unknown_key, bad_signature, replayed, claim_mismatch, wrong_request.
   * @param string $message
   *   Details for the log.
   */
  public function __construct(string $reason, string $message = '') {
    $this->reason = $reason;
    parent::__construct($message !== '' ? $message : $reason);
  }

}
