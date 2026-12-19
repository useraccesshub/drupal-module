<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Symfony\Component\HttpFoundation\Cookie;

/**
 * The sign-in state cookie: SameSite=None, so the hub's POST carries it.
 *
 * Drupal 8.6 and 8.7's Symfony takes SameSite=None in the Cookie
 * constructor; Drupal 8.0 to 8.5's can't, so this cookie appends it to the
 * header it sends.
 */
final class StateCookie extends Cookie {

  /**
   * A SameSite=None, secure, HTTP-only cookie for a path.
   *
   * @param string $name
   *   The name.
   * @param string $value
   *   The value; empty to clear it.
   * @param int $expire
   *   When it expires, in seconds since the epoch.
   * @param string $path
   *   The path.
   *
   * @return \Symfony\Component\HttpFoundation\Cookie
   *   The cookie.
   */
  public static function make(string $name, string $value, int $expire, string $path): Cookie {
    if (defined(Cookie::class . '::SAMESITE_NONE')) {
      return new Cookie($name, $value, $expire, $path, NULL, TRUE, TRUE, FALSE, 'none');
    }
    return new self($name, $value, $expire, $path, NULL, TRUE, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function __toString() {
    return parent::__toString() . '; samesite=none';
  }

}
