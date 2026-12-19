<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\State\StateInterface;

/**
 * The addresses of this site the hub has registered (sso-protocol.md §3).
 *
 * A site ID copied with the database or config to another address doesn't
 * make that address an environment. The spoke learns its registered
 * addresses from a Connect exchange made at the address, and from any
 * verified hub token addressed to it: the hub sends tokens only to
 * registered environments, so this also covers sites connected by script.
 * Kept in state, so a copied database carries the old addresses but not
 * the new one.
 */
final class Origins {

  /**
   * The state.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  private $state;

  /**
   * The invalidator.
   *
   * @var \Drupal\Core\Cache\CacheTagsInvalidatorInterface|null
   */
  private $invalidator;

  /**
   * State key: the registered origins.
   */
  public const STATE = 'useraccesshub.origins';

  /**
   * The most origins kept; the oldest are dropped.
   */
  public const MAX = 50;

  /**
   * The cache tag of anything that depends on the registered origins.
   */
  public const CACHE_TAG = 'useraccesshub_origins';

  public function __construct(StateInterface $state, ?CacheTagsInvalidatorInterface $invalidator = NULL) {
    $this->state = $state;
    $this->invalidator = $invalidator;
  }

  /**
   * Whether the hub has registered this origin as one of the site's.
   *
   * @phpstan-impure
   */
  public function isRegistered(string $origin): bool {
    return in_array(strtolower($origin), $this->all(), TRUE);
  }

  /**
   * Records a registered origin.
   */
  public function add(string $origin): void {
    $origin = strtolower($origin);
    $origins = $this->all();
    if (in_array($origin, $origins, TRUE)) {
      return;
    }
    $origins[] = $origin;
    $this->state->set(self::STATE, array_slice($origins, -self::MAX));
    if ($this->invalidator !== NULL) {
      $this->invalidator->invalidateTags([self::CACHE_TAG]);
    }
  }

  /**
   * Forgets every origin, as when disconnecting.
   */
  public function clear(): void {
    $this->state->delete(self::STATE);
    if ($this->invalidator !== NULL) {
      $this->invalidator->invalidateTags([self::CACHE_TAG]);
    }
  }

  /**
   * The registered origins.
   *
   * @return list<string>
   *   Lowercase origins.
   *
   * @phpstan-impure
   */
  public function all(): array {
    $origins = $this->state->get(self::STATE, []);
    return is_array($origins) ? array_values(array_filter($origins, 'is_string')) : [];
  }

}
