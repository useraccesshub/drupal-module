<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Jwt;

/**
 * Base64url without padding (RFC 7515).
 */
final class Base64Url {

  /**
   * Encodes bytes.
   */
  public static function encode(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }

  /**
   * Decodes a base64url string.
   *
   * @throws \InvalidArgumentException
   *   When it isn't base64url.
   */
  public static function decode(string $text): string {
    if (!preg_match('/^[A-Za-z0-9_-]*$/', $text)) {
      throw new \InvalidArgumentException('Not base64url.');
    }
    $bytes = base64_decode(strtr($text, '-_', '+/'), TRUE);
    if ($bytes === FALSE) {
      throw new \InvalidArgumentException('Not base64url.');
    }
    return $bytes;
  }

}
