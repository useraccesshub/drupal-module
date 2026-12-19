<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Jwt;

/**
 * Turns an RSA JWK into a PEM public key for openssl_verify().
 */
final class Rsa {

  /**
   * The smallest modulus accepted, in bits.
   */
  public const MIN_BITS = 2048;

  /**
   * A PEM public key from a JWK's n and e.
   *
   * @throws \Drupal\useraccesshub\Jwt\InvalidToken
   *   When the key isn't a usable RSA key.
   */
  public static function pemFromJwk(string $n, string $e): string {
    try {
      $modulus = ltrim(Base64Url::decode($n), "\0");
      $exponent = ltrim(Base64Url::decode($e), "\0");
    }
    catch (\InvalidArgumentException $exception) {
      throw new InvalidToken('unknown_key', 'The hub\'s key isn\'t valid base64url.');
    }
    if (strlen($modulus) * 8 < self::MIN_BITS || $exponent === '') {
      throw new InvalidToken('unknown_key', 'The hub\'s key is too small.');
    }
    // RSAPublicKey ::= SEQUENCE { modulus INTEGER, publicExponent INTEGER }.
    $rsaKey = self::sequence(self::integer($modulus) . self::integer($exponent));
    // SubjectPublicKeyInfo with the rsaEncryption OID and NULL parameters.
    $algorithm = self::sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
    $info = self::sequence($algorithm . "\x03" . self::length(strlen($rsaKey) + 1) . "\x00" . $rsaKey);
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($info), 64, "\n") . "-----END PUBLIC KEY-----\n";
  }

  /**
   * A DER INTEGER for an unsigned big-endian number.
   */
  private static function integer(string $bytes): string {
    if (ord($bytes[0]) > 0x7f) {
      $bytes = "\0" . $bytes;
    }
    return "\x02" . self::length(strlen($bytes)) . $bytes;
  }

  /**
   * A DER SEQUENCE.
   */
  private static function sequence(string $contents): string {
    return "\x30" . self::length(strlen($contents)) . $contents;
  }

  /**
   * A DER length.
   */
  private static function length(int $length): string {
    if ($length < 0x80) {
      return chr($length);
    }
    $bytes = ltrim(pack('N', $length), "\0");
    return chr(0x80 | strlen($bytes)) . $bytes;
  }

}
