<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The module's Status report entries.
 *
 * Drupal 11.3 added hook_runtime_requirements() and deprecated
 * hook_requirements(); 11.0 to 11.2 still call useraccesshub_requirements(),
 * which uses the same checks. Severity is RequirementSeverity from 11.2 and
 * the REQUIREMENT_* constants before it (Drupal 12 removed them).
 */
final class Requirements {

  /**
   * Implements hook_runtime_requirements().
   *
   * @phpstan-return array<string, array<string, mixed>>
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    return self::check(TRUE);
  }

  /**
   * The checks: OpenSSL, and at runtime the hub's address.
   *
   * @param bool $runtime
   *   FALSE at install, when the module's services don't exist yet.
   *
   * @return array<string, array<string, mixed>>
   *   Requirements, keyed by name.
   */
  public static function check(bool $runtime): array {
    $openssl = function_exists('openssl_verify');
    $requirements = [
      'useraccesshub_openssl' => [
        'title' => new TranslatableMarkup('OpenSSL for User Access Hub'),
        'value' => $openssl ? new TranslatableMarkup('Available') : new TranslatableMarkup('Missing'),
        'description' => $openssl ? '' : new TranslatableMarkup("User Access Hub checks the hub's signatures with PHP's OpenSSL extension. Ask your host to enable it."),
        'severity' => self::severity($openssl ? 'OK' : 'Error'),
      ],
    ];
    if ($runtime) {
      $connection = \Drupal::service('useraccesshub.connection');
      if (!$connection->isProductionHub()) {
        $requirements['useraccesshub_hub'] = [
          'title' => new TranslatableMarkup('User Access Hub address'),
          'value' => $connection->hubUrl(),
          'description' => new TranslatableMarkup('This site uses a non-production hub, set with UAH_HUB_URL in settings.php. Remove it before going live.'),
          'severity' => self::severity('Warning'),
        ];
      }
    }
    return $requirements;
  }

  /**
   * A severity this core understands.
   *
   * @param string $level
   *   Info, OK, Warning or Error.
   */
  public static function severity(string $level): mixed {
    if (enum_exists(RequirementSeverity::class)) {
      return constant(RequirementSeverity::class . '::' . $level);
    }
    return constant('REQUIREMENT_' . strtoupper($level));
  }

}
