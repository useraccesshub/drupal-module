<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * The addresses (origins) the hub knows this site by.
 *
 * The hub sends tokens only to registered environments, so an origin is
 * recorded once a token for it verifies. At most MAX are kept.
 */
final class Origins {

  /**
   * The settings.
   *
   * @var \Drupal\useraccesshub\Settings
   */
  private $settings;

  /**
   * The variable, without its prefix.
   */
  const NAME = 'origins';

  /**
   * The most origins kept.
   */
  const MAX = 50;

  /**
   * Builds the origins.
   */
  public function __construct(Settings $settings) {
    $this->settings = $settings;
  }

  /**
   * Whether an origin is registered with the hub.
   */
  public function isRegistered(string $origin): bool {
    return in_array(strtolower($origin), $this->all(), TRUE);
  }

  /**
   * Records an origin.
   */
  public function add(string $origin) {
    $origin = strtolower($origin);
    $origins = $this->all();
    if (in_array($origin, $origins, TRUE)) {
      return;
    }
    $origins[] = $origin;
    $this->settings->set(self::NAME, array_slice($origins, -self::MAX));
  }

  /**
   * Forgets every origin.
   */
  public function clear() {
    $this->settings->delete([self::NAME]);
  }

  /**
   * The registered origins.
   *
   * @return string[]
   *   The origins, lowercase.
   */
  public function all(): array {
    $origins = $this->settings->get(self::NAME, []);
    return is_array($origins) ? array_values(array_filter($origins, 'is_string')) : [];
  }

}
