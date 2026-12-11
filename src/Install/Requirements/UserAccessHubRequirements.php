<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Install-time requirements (Drupal 11.3 and later).
 *
 * Core loads this file on its own before the module is installed, so it
 * can't use the module's other classes.
 */
final class UserAccessHubRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   *
   * @phpstan-return array<string, array<string, mixed>>
   */
  public static function getRequirements(): array {
    $openssl = function_exists('openssl_verify');
    return [
      'useraccesshub_openssl' => [
        'title' => new TranslatableMarkup('OpenSSL for User Access Hub'),
        'value' => $openssl ? new TranslatableMarkup('Available') : new TranslatableMarkup('Missing'),
        'description' => $openssl ? '' : new TranslatableMarkup("User Access Hub checks the hub's signatures with PHP's OpenSSL extension. Ask your host to enable it."),
        'severity' => $openssl ? RequirementSeverity::OK : RequirementSeverity::Error,
      ],
    ];
  }

}
