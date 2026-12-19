<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\useraccesshub\Connect\Connector;

/**
 * The connection's own checks (sso-protocol.md §15).
 *
 * Run hourly on cron and with Run checks now: fetch the hub's keys. The
 * results are worked out from what's stored, so the Connection tab and the
 * Status report always agree: keys fetched, the server clock against the
 * Date of the last key fetch, HTTPS on the registered addresses, and when
 * the hub's last signed message arrived.
 */
final class Checks {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The key set.
   *
   * @var \Drupal\useraccesshub\KeySet
   */
  private $keySet;

  /**
   * The origins.
   *
   * @var \Drupal\useraccesshub\Origins
   */
  private $origins;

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
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  private $dateFormatter;

  use StringTranslationTrait;

  /**
   * How often cron runs the checks, in seconds.
   */
  const INTERVAL = 3600;

  /**
   * A clock further out than this, in seconds, fails SSO logins.
   */
  const CLOCK_LIMIT = 30;

  /**
   * Warn after this long without a message from the hub, in seconds.
   */
  const MESSAGE_LIMIT = 2 * 86400;

  /**
   * State key: when the checks last ran.
   */
  const STATE_RAN = 'useraccesshub.checks_ran';

  /**
   * State key: the last signed message from the hub, {time, type}.
   */
  const STATE_LAST_MESSAGE = 'useraccesshub.last_message';

  /**
   * State key: when the hub verified each address, origin => time.
   */
  const STATE_VERIFIED = 'useraccesshub.verified';

  /**
   * Local development hosts, which the hub never contacts (§3).
   */
  const LOCAL_HOST = '/^(localhost|127\.0\.0\.1|\[::1\]|.+\.(ddev\.site|lndo\.site|test|localhost))$/';

  public function __construct(Connection $connection, KeySet $keySet, Origins $origins, StateInterface $state, TimeInterface $time, DateFormatterInterface $dateFormatter, TranslationInterface $translation) {
    $this->connection = $connection;
    $this->keySet = $keySet;
    $this->origins = $origins;
    $this->state = $state;
    $this->time = $time;
    $this->dateFormatter = $dateFormatter;
    $this->setStringTranslation($translation);
  }

  /**
   * Runs the checks if an hour has passed: for hook_cron().
   */
  public function cron() {
    $ran = $this->state->get(self::STATE_RAN);
    if (!is_int($ran) || $this->time->getCurrentTime() - $ran >= self::INTERVAL) {
      $this->run();
    }
  }

  /**
   * Runs the checks now.
   */
  public function run() {
    if ($this->connection->isConnected()) {
      $this->keySet->refresh();
    }
    $this->state->set(self::STATE_RAN, $this->time->getCurrentTime());
  }

  /**
   * When the checks last ran, if ever.
   *
   * @phpstan-impure
   *
   * @return int|null
   *   When, or NULL if never.
   */
  public function lastRun() {
    $ran = $this->state->get(self::STATE_RAN);
    return is_int($ran) ? $ran : NULL;
  }

  /**
   * Records a signed message from the hub: for the spoke API endpoints.
   *
   * @param string $type
   *   What it was: notification, verification, roles request, package
   *   report.
   * @param string|null $origin
   *   For a verification, the address the hub reached.
   */
  public function recordMessage(string $type, string $origin = NULL) {
    $now = $this->time->getCurrentTime();
    $this->state->set(self::STATE_LAST_MESSAGE, ['time' => $now, 'type' => $type]);
    if ($origin !== NULL) {
      $verified = $this->state->get(self::STATE_VERIFIED, []);
      $verified = is_array($verified) ? $verified : [];
      $verified[strtolower($origin)] = $now;
      $this->state->set(self::STATE_VERIFIED, array_slice($verified, -Origins::MAX, NULL, TRUE));
    }
  }

  /**
   * When the hub last reached an address, if ever.
   *
   * @phpstan-impure
   *
   * @return int|null
   *   When the hub last reached the address, or NULL.
   */
  public function verified(string $origin) {
    $verified = $this->state->get(self::STATE_VERIFIED, []);
    $time = is_array($verified) ? ($verified[strtolower($origin)] ?? NULL) : NULL;
    return is_int($time) ? $time : NULL;
  }

  /**
   * Whether an address is a local development one.
   */
  public static function isLocal(string $origin): bool {
    $host = parse_url($origin, PHP_URL_HOST);
    return is_string($host) && preg_match(self::LOCAL_HOST, strtolower($host)) === 1;
  }

  /**
   * The results, for a connected site.
   *
   * @return array<string, array{level: string, title: \Drupal\Core\StringTranslation\TranslatableMarkup, value: \Drupal\Core\StringTranslation\TranslatableMarkup, description: \Drupal\Core\StringTranslation\TranslatableMarkup|null}>
   *   Keyed by check: keys, clock, https, messages. Each has a level (ok,
   *   warning or error), a title, a short value and maybe a description.
   *
   * @phpstan-impure
   */
  public function results(): array {
    $fetch = $this->keySet->lastFetch();
    return [
      'keys' => $this->keysResult($fetch),
      'clock' => $this->clockResult($fetch),
      'https' => $this->httpsResult(),
      'messages' => $this->messagesResult(),
    ];
  }

  /**
   * The worst level among the results: ok, warning or error.
   *
   * @param array<string, array{level: string}> $results
   *   From results().
   */
  public static function worst(array $results): string {
    $levels = array_column($results, 'level');
    return in_array('error', $levels, TRUE) ? 'error' : (in_array('warning', $levels, TRUE) ? 'warning' : 'ok');
  }

  /**
   * The hub's public keys.
   *
   * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, count: int}|null $fetch
   *   The last fetch.
   *
   * @return array{level: string, title: \Drupal\Core\StringTranslation\TranslatableMarkup, value: \Drupal\Core\StringTranslation\TranslatableMarkup, description: \Drupal\Core\StringTranslation\TranslatableMarkup|null}
   *   The result.
   */
  private function keysResult($fetch): array {
    $title = $this->t("Hub's public keys");
    if ($fetch === NULL) {
      return [
        'level' => 'warning',
        'title' => $title,
        'value' => $this->t('Not fetched yet'),
        'description' => $this->t('They are fetched when the checks run and when someone logs in.'),
      ];
    }
    if ($fetch['error'] === NULL) {
      return [
        'level' => 'ok',
        'title' => $title,
        'value' => $this->t('Fetched @time', ['@time' => $this->date($fetch['fetched'])]),
        'description' => NULL,
      ];
    }
    $held = $fetch['count'] > 0
      ? $this->t('This site keeps using the keys fetched @time, so logins still work for now.', ['@time' => $this->date($fetch['fetched'])])
      : $this->t('This site has no keys yet, so nobody can log in through the hub.');
    return [
      'level' => $fetch['count'] > 0 ? 'warning' : 'error',
      'title' => $title,
      'value' => $this->t("Couldn't fetch them"),
      'description' => $this->t('@error Check that this site can make HTTPS requests to @url. @held', [
        '@error' => $fetch['error'],
        '@url' => $fetch['url'],
        '@held' => $held,
      ]),
    ];
  }

  /**
   * The server clock, against the Date header of the last key fetch.
   *
   * @param array{url: string, fetched: int, date: int|null, etag: string, error: string|null, count: int}|null $fetch
   *   The last fetch.
   *
   * @return array{level: string, title: \Drupal\Core\StringTranslation\TranslatableMarkup, value: \Drupal\Core\StringTranslation\TranslatableMarkup, description: \Drupal\Core\StringTranslation\TranslatableMarkup|null}
   *   The result.
   */
  private function clockResult($fetch): array {
    $title = $this->t('Server clock');
    if ($fetch === NULL || $fetch['date'] === NULL || $fetch['fetched'] === 0) {
      return [
        'level' => 'warning',
        'title' => $title,
        'value' => $this->t('Not checked yet'),
        'description' => $this->t("It's compared with the hub's clock when the keys are fetched."),
      ];
    }
    $offset = $fetch['fetched'] - $fetch['date'];
    $seconds = abs($offset);
    if ($seconds <= self::CLOCK_LIMIT) {
      return [
        'level' => 'ok',
        'title' => $title,
        'value' => $this->formatPlural(max(1, $seconds), 'Correct: within 1 second of the hub', 'Correct: within @count seconds of the hub'),
        'description' => NULL,
      ];
    }
    return [
      'level' => 'error',
      'title' => $title,
      'value' => $offset > 0
        ? $this->formatPlural($seconds, '1 second fast', '@count seconds fast')
        : $this->formatPlural($seconds, '1 second slow', '@count seconds slow'),
      'description' => $this->t('Logins through the hub only work for 60 seconds, so some will fail. Ask your host to turn on automatic time sync (NTP).'),
    ];
  }

  /**
   * HTTPS on every registered address the hub contacts.
   *
   * @return array{level: string, title: \Drupal\Core\StringTranslation\TranslatableMarkup, value: \Drupal\Core\StringTranslation\TranslatableMarkup, description: \Drupal\Core\StringTranslation\TranslatableMarkup|null}
   *   The result.
   */
  private function httpsResult(): array {
    $plain = array_filter($this->origins->all(), function (string $origin) {
        return strncmp($origin, 'https://', strlen('https://')) !== 0 && !self::isLocal($origin);
    });
    if ($plain === []) {
      return ['level' => 'ok', 'title' => $this->t('HTTPS'), 'value' => $this->t('On'), 'description' => NULL];
    }
    return [
      'level' => 'error',
      'title' => $this->t('HTTPS'),
      'value' => $this->t('Off'),
      'description' => $this->t('@origins must use HTTPS. The hub only sends logins to HTTPS addresses, except local ones.', [
        '@origins' => implode(', ', $plain),
      ]),
    ];
  }

  /**
   * Signed messages from the hub.
   *
   * @return array{level: string, title: \Drupal\Core\StringTranslation\TranslatableMarkup, value: \Drupal\Core\StringTranslation\TranslatableMarkup, description: \Drupal\Core\StringTranslation\TranslatableMarkup|null}
   *   The result.
   */
  private function messagesResult(): array {
    $title = $this->t('Messages from the hub');
    $last = $this->state->get(self::STATE_LAST_MESSAGE);
    $now = $this->time->getCurrentTime();
    $firewall = $this->t("If this site is behind a firewall or a password, allow the hub's addresses and exclude /spoke/api/. Until then, removals reach this site only when someone logs in, or when their session ends.");
    if (!is_array($last) || !is_int($last['time'] ?? NULL)) {
      $connected = $this->state->get(Connector::STATE_CONNECTED);
      $since = is_array($connected) && is_int($connected['connected'] ?? NULL) ? $connected['connected'] : NULL;
      $overdue = $since !== NULL && $now - $since > self::MESSAGE_LIMIT;
      return [
        'level' => $overdue ? 'warning' : 'ok',
        'title' => $title,
        'value' => $this->t('None yet'),
        'description' => $overdue ? $firewall : $this->t('The hub sends at least one a day.'),
      ];
    }
    $age = $now - $last['time'];
    if ($age <= self::MESSAGE_LIMIT) {
      return [
        'level' => 'ok',
        'title' => $title,
        'value' => $this->t('Arriving'),
        'description' => $this->t('Last one @time (@type).', [
          '@time' => $this->date($last['time']),
          '@type' => (string) ($last['type'] ?? ''),
        ]),
      ];
    }
    return [
      'level' => 'warning',
      'title' => $title,
      'value' => $this->formatPlural(intdiv($age, 86400), 'None for 1 day', 'None for @count days'),
      'description' => $this->t('The last one arrived @time. @firewall', [
        '@time' => $this->date($last['time']),
        '@firewall' => $firewall,
      ]),
    ];
  }

  /**
   * A time, in the site's medium format.
   */
  private function date(int $time): string {
    return $this->dateFormatter->format($time, 'medium');
  }

}
