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
   * Builds the exception.
   *
   * @param string $reason
   *   One of: malformed, wrong_algorithm, wrong_type, not_connected,
   *   wrong_site, wrong_issuer, wrong_audience, expired, not_yet_valid,
   *   unknown_key, bad_signature, replayed, claim_mismatch, wrong_request.
   * @param string $message
   *   Details for the log.
   */
  public function __construct(public readonly string $reason, string $message = '') {
    parent::__construct($message !== '' ? $message : $reason);
  }

}
