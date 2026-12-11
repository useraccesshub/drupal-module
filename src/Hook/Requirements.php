<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\useraccesshub\Checks;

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
   * The checks: OpenSSL, and at runtime the connection and its checks.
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
      $requirements['useraccesshub_connection'] = self::connection();
    }
    return $requirements;
  }

  /**
   * The connection: not connected, not at this address, or the checks.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  private static function connection(): array {
    $settings = Url::fromRoute('useraccesshub.settings')->toString();
    $requirement = ['title' => new TranslatableMarkup('User Access Hub')];
    $origin = \Drupal::request()->getSchemeAndHttpHost();
    $status = \Drupal::service('useraccesshub.connector')->status($origin);
    if ($status === 'not_connected') {
      return $requirement + [
        'value' => new TranslatableMarkup('Not connected'),
        'description' => new TranslatableMarkup('Nobody can log in through the hub until this site is <a href=":settings">connected</a>.', [':settings' => $settings]),
        'severity' => self::severity('Warning'),
      ];
    }
    if ($status === 'unregistered') {
      return $requirement + [
        'value' => new TranslatableMarkup("This address isn't connected"),
        'description' => new TranslatableMarkup('Logins through the hub are refused at @origin until you <a href=":settings">connect this environment</a>.', [
          '@origin' => $origin,
          ':settings' => $settings,
        ]),
        'severity' => self::severity('Warning'),
      ];
    }
    $results = \Drupal::service('useraccesshub.checks')->results();
    $worst = Checks::worst($results);
    $problems = [];
    foreach ($results as $result) {
      if ($result['level'] !== 'ok') {
        $problems[] = $result['title'] . ': ' . $result['value'] . ($result['description'] !== NULL ? '. ' . $result['description'] : '');
      }
    }
    return $requirement + [
      'value' => match ($worst) {
        'ok' => new TranslatableMarkup('Connected'),
        'warning' => new TranslatableMarkup('Connected, with warnings'),
        default => new TranslatableMarkup('Connected, but checks are failing'),
      },
      'description' => $problems === [] ? '' : [
        '#theme' => 'item_list',
        '#items' => $problems,
        '#suffix' => (string) new TranslatableMarkup('See the <a href=":settings">Connection tab</a>.', [':settings' => $settings]),
      ],
      'severity' => self::severity(match ($worst) {
        'ok' => 'OK',
        'warning' => 'Warning',
        default => 'Error',
      }),
    ];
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
    // Drupal 10 defines the constants in install.inc, which isn't loaded on
    // every request.
    if (!defined('REQUIREMENT_OK')) {
      require_once DRUPAL_ROOT . '/core/includes/install.inc';
    }
    return constant('REQUIREMENT_' . strtoupper($level));
  }

}
