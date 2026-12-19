<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Where the hub is, and whether this site is connected to it.
 *
 * The site stores three non-secret values (sso-protocol.md §1): its site
 * ID, the hub's issuer and the key set URL. Empty issuer and keys URL mean
 * the production hub. For a non-production hub, settings.php defines:
 *
 * @code
 * define('UAH_HUB_URL', 'https://api.useraccesshub.com.ddev.site');
 * // Optional; these default from UAH_HUB_URL.
 * define('UAH_KEYS_URL', 'https://api.useraccesshub.com.ddev.site/v1/hub/keys');
 * define('UAH_WWW_URL', 'https://useraccesshub.com.ddev.site');
 * @endcode
 */
final class Connection {

  /**
   * The settings.
   *
   * @var \Drupal\useraccesshub\Settings
   */
  private $settings;

  /**
   * The hub, keys and www URLs from UAH_* constants in settings.php.
   *
   * @var array{hub?: string, keys?: string, www?: string}
   */
  private $overrides = [];

  /**
   * The production hub's API: its issuer.
   */
  const PRODUCTION_HUB = 'https://api.useraccesshub.com';

  /**
   * The production hub's public key set.
   */
  const PRODUCTION_KEYS = 'https://keys.useraccesshub.com/v1/keys.json';

  /**
   * The production hub's website, where people approve a connection.
   */
  const PRODUCTION_WWW = 'https://www.useraccesshub.com';

  /**
   * What a site ID looks like.
   */
  const SITE_ID_PATTERN = '/^uahs_[0-9A-Za-z]{26}$/';

  /**
   * Builds the connection.
   *
   * @param \Drupal\useraccesshub\Settings $settings
   *   The settings.
   * @param array{hub?: string, keys?: string, www?: string} $overrides
   *   Non-production addresses, from settings.php constants.
   */
  public function __construct(Settings $settings, array $overrides = []) {
    $this->settings = $settings;
    $this->overrides = $overrides;
  }

  /**
   * The connection, with overrides from UAH_* constants in settings.php.
   */
  public static function fromConstants(Settings $settings): self {
    $overrides = [];
    foreach (['hub' => 'UAH_HUB_URL', 'keys' => 'UAH_KEYS_URL', 'www' => 'UAH_WWW_URL'] as $key => $constant) {
      $value = defined($constant) ? constant($constant) : NULL;
      if (is_string($value) && $value !== '') {
        $overrides[$key] = rtrim($value, '/');
      }
    }
    // SimpleTest's sites share settings.php, so a test sets its fake hub in
    // a variable, which counts only in a test: a request signed with the
    // site's hash salt (drupal_valid_test_ua()), or the test runner.
    $test = $settings->string('test_hub_url');
    if (!isset($overrides['hub']) && $test !== '' && (drupal_valid_test_ua() || !empty($GLOBALS['drupal_test_info']['test_run_id']))) {
      $overrides['hub'] = rtrim($test, '/');
    }
    return new self($settings, $overrides);
  }

  /**
   * The site ID, or NULL when the site isn't connected.
   *
   * @return string|null
   *   The site's ID, or NULL if it isn't connected.
   */
  public function siteId() {
    $id = $this->settings->string('site_id');
    return preg_match(self::SITE_ID_PATTERN, $id) ? $id : NULL;
  }

  /**
   * Whether the site has a site ID.
   */
  public function isConnected(): bool {
    return $this->siteId() !== NULL;
  }

  /**
   * The hub's API base URL, without a trailing slash.
   */
  public function hubUrl(): string {
    return $this->overrides['hub'] ?? self::PRODUCTION_HUB;
  }

  /**
   * The issuer tokens must carry: recorded at connect, else the hub's.
   */
  public function issuer(): string {
    return rtrim($this->settings->string('issuer'), '/') ?: $this->hubUrl();
  }

  /**
   * Where the hub's public keys are published.
   *
   * A UAH_KEYS_URL constant wins, then the URL recorded at connect, then
   * the hub's default: production's static key set, or the API's own
   * /v1/hub/keys for a non-production hub.
   */
  public function keysUrl(): string {
    if (isset($this->overrides['keys'])) {
      return $this->overrides['keys'];
    }
    $recorded = $this->settings->string('keys_url');
    if ($recorded !== '') {
      return $recorded;
    }
    return $this->isProductionHub() ? self::PRODUCTION_KEYS : $this->hubUrl() . '/v1/hub/keys';
  }

  /**
   * The hub's website, where the Connect button sends people.
   *
   * For a non-production hub without UAH_WWW_URL, the API's address with
   * its leading "api." removed (api.example.com → example.com).
   */
  public function wwwUrl(): string {
    if (isset($this->overrides['www'])) {
      return $this->overrides['www'];
    }
    if ($this->isProductionHub()) {
      return self::PRODUCTION_WWW;
    }
    return (string) preg_replace('#^(https?://)api\.#', '$1', $this->hubUrl());
  }

  /**
   * Whether this site talks to the production hub.
   */
  public function isProductionHub(): bool {
    return $this->hubUrl() === self::PRODUCTION_HUB;
  }

}
