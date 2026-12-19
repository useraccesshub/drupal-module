<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Drupal\user\RoleInterface;

/**
 * The managed roles: the only roles the hub can give (sso-protocol.md §8).
 *
 * The list is config, set on the site, so it's exported and can be
 * overridden per environment; the hub can't change it. Roles that no
 * longer exist, and Anonymous and Authenticated, never count.
 */
final class ManagedRoles {

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  private $configFactory;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  private $entityTypeManager;

  /**
   * The state.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  private $state;

  /**
   * The time.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  private $time;

  /**
   * State key: when the hub last read the list.
   */
  const STATE_READ = 'useraccesshub.roles_read';

  /**
   * Roles that can't be managed.
   */
  const BUILT_IN = [AccountInterface::ANONYMOUS_ROLE, AccountInterface::AUTHENTICATED_ROLE];

  public function __construct(ConfigFactoryInterface $configFactory, EntityTypeManagerInterface $entityTypeManager, StateInterface $state, TimeInterface $time) {
    $this->configFactory = $configFactory;
    $this->entityTypeManager = $entityTypeManager;
    $this->state = $state;
    $this->time = $time;
  }

  /**
   * The managed role IDs that exist, in the site's role order.
   *
   * @return list<string>
   *   Role IDs.
   */
  public function ids(): array {
    $managed = $this->configFactory->get('useraccesshub.settings')->get('roles');
    $managed = is_array($managed) ? $managed : [];
    return array_values(array_filter(array_keys($this->available()), function (string $id) use ($managed) {
        return in_array($id, $managed, TRUE);
    }));
  }

  /**
   * The ceiling: keeps only the roles the hub may give.
   *
   * @param array<mixed> $roles
   *   Role IDs, as an SSO token or notification lists them.
   *
   * @return list<string>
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
   * @return list<array{machine_name: string, label: string, admin_level: bool}>
   *   Machine name, label, and admin_level (always FALSE on Drupal).
   */
  public function report(): array {
    $available = $this->available();
    return array_map(function (string $id) use ($available) {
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
   * @return array<string, string>
   *   Labels, keyed by role ID.
   */
  public function available(): array {
    $entities = array_filter(
      $this->entityTypeManager->getStorage('user_role')->loadMultiple(),
      function (RoleInterface $role) {
          return !in_array($role->id(), self::BUILT_IN, TRUE);
      }
    );
    uasort($entities, function (RoleInterface $a, RoleInterface $b) {
        return $a->getWeight() <=> $b->getWeight();
    });
    $roles = [];
    foreach ($entities as $role) {
      $roles[(string) $role->id()] = (string) $role->label();
    }
    return $roles;
  }

  /**
   * Records that the hub read the list: for the roles endpoint.
   */
  public function recordRead() {
    $this->state->set(self::STATE_READ, $this->time->getCurrentTime());
  }

  /**
   * When the hub last read the list, if ever.
   *
   * @return int|null
   *   When, or NULL if never.
   */
  public function lastRead() {
    $read = $this->state->get(self::STATE_READ);
    return is_int($read) ? $read : NULL;
  }

}
