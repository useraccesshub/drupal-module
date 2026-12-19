<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * The managed roles: the only roles the hub can give (sso-protocol.md §8).
 *
 * The list is a variable, set on the site (and can be overridden per
 * environment in settings.php); the hub can't change it. Roles that no
 * longer exist, and Anonymous and Authenticated, never count. A role's
 * machine name is its role ID: Drupal 7 role names can be renamed and
 * contain spaces.
 */
final class ManagedRoles {

  /**
   * The settings.
   *
   * @var \Drupal\useraccesshub\Settings
   */
  private $settings;

  /**
   * The time.
   *
   * @var \Drupal\useraccesshub\ClockInterface
   */
  private $time;

  /**
   * Variable: when the hub last read the list.
   */
  const STATE_READ = 'roles_read';

  /**
   * Builds the managed roles.
   */
  public function __construct(Settings $settings, ClockInterface $time) {
    $this->settings = $settings;
    $this->time = $time;
  }

  /**
   * The managed role IDs that exist, in the site's role order.
   *
   * @return string[]
   *   Role IDs, as strings.
   */
  public function ids(): array {
    $managed = $this->settings->get('roles', []);
    $managed = is_array($managed) ? array_map('strval', $managed) : [];
    // PHP makes numeric keys integers: role IDs go out as strings.
    $ids = array_map('strval', array_keys($this->available()));
    return array_values(array_filter($ids, function ($id) use ($managed) {
      return in_array($id, $managed, TRUE);
    }));
  }

  /**
   * The ceiling: keeps only the roles the hub may give.
   *
   * @param array $roles
   *   Role IDs, as an SSO token or notification lists them.
   *
   * @return string[]
   *   Those that are managed; anything else is dropped.
   */
  public function filter(array $roles): array {
    $managed = $this->ids();
    return array_values(array_unique(array_filter($roles, function ($role) use ($managed) {
      return is_string($role) && in_array($role, $managed, TRUE);
    })));
  }

  /**
   * The list as the connect exchange and the roles endpoint send it.
   *
   * @return array<int, array{machine_name: string, label: string, admin_level: bool}>
   *   Machine name (the role ID), label, and admin_level (always FALSE on
   *   Drupal).
   */
  public function report(): array {
    $available = $this->available();
    return array_map(function ($id) use ($available) {
      return [
        'machine_name' => $id,
        'label' => $available[$id],
        'admin_level' => FALSE,
      ];
    }, $this->ids());
  }

  /**
   * The roles that can be managed, in the site's order.
   *
   * @return array<int|string, string>
   *   Names, keyed by role ID (an integer key: cast it to a string).
   */
  public function available(): array {
    $roles = [];
    foreach (user_roles(TRUE) as $rid => $name) {
      if ((int) $rid !== DRUPAL_AUTHENTICATED_RID) {
        $roles[(string) $rid] = (string) $name;
      }
    }
    return $roles;
  }

  /**
   * Records that the hub read the list.
   */
  public function recordRead() {
    $this->settings->set(self::STATE_READ, $this->time->getCurrentTime());
  }

  /**
   * When the hub last read the list, if ever.
   *
   * @return int|null
   *   When, or NULL if never.
   */
  public function lastRead() {
    $read = $this->settings->get(self::STATE_READ);
    return is_int($read) ? $read : NULL;
  }

}
