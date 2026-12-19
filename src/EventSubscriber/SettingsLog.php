<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Logs changes to the module's settings (sso-protocol.md §11).
 *
 * However they're made: the settings tabs, drush config:set or a config
 * import. Connecting and disconnecting log themselves, so the site ID
 * isn't logged here.
 */
final class SettingsLog implements EventSubscriberInterface {

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $logger;

  /**
   * The settings logged, with their names.
   */
  const KEYS = [
    'roles' => 'Managed roles',
    'session_lifetime' => 'Longest login session (seconds)',
    'redirect' => 'After logging in, go to',
    'issuer' => 'Issuer',
    'keys_url' => 'Keys URL',
  ];

  public function __construct(LoggerInterface $logger) {
    $this->logger = $logger;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The events, with their methods.
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  /**
   * Logs each changed setting.
   */
  public function onSave(ConfigCrudEvent $event) {
    $config = $event->getConfig();
    // Not when the settings are first created, on install.
    if ($config->getName() !== 'useraccesshub.settings' || $config->getOriginal() === []) {
      return;
    }
    foreach (self::KEYS as $key => $label) {
      if (!$event->isChanged($key)) {
        continue;
      }
      $this->logger->notice('Changed "@setting" from @old to @new.', [
        '@setting' => $label,
        '@old' => self::show($config->getOriginal($key)),
        '@new' => self::show($config->get($key)),
      ]);
    }
  }

  /**
   * A setting's value, for the log.
   *
   * @param mixed $value
   *   The setting's value.
   */
  private static function show($value): string {
    if (is_array($value)) {
      $value = implode(', ', array_map('strval', $value));
    }
    $value = (string) $value;
    return $value === '' ? '(none)' : $value;
  }

}
