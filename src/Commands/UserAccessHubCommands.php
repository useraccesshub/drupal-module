<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Commands;

use Drupal\useraccesshub\Disconnect;
use Drush\Commands\DrushCommands;

/**
 * Disconnects from User Access Hub, for Drush 10 to 13 (drush.services.yml).
 */
final class UserAccessHubCommands extends DrushCommands {

  /**
   * Disconnecting.
   *
   * @var \Drupal\useraccesshub\Disconnect
   */
  private $disconnect;

  /**
   * Constructs the commands.
   */
  public function __construct(Disconnect $disconnect) {
    $this->disconnect = $disconnect;
    parent::__construct();
  }

  /**
   * Disconnect from User Access Hub, choosing what happens to linked accounts.
   *
   * @param array{accounts: string} $options
   *   The options.
   *
   * @command uah:disconnect
   * @option accounts What happens to the accounts linked to the hub: keep (as normal accounts), block, or delete (content to Anonymous).
   * @usage drush uah:disconnect --accounts=block
   *   Disconnect and block the linked accounts.
   */
  public function disconnect(array $options = ['accounts' => 'keep']): int {
    $io = $this->io();
    $confirm = function (string $text) use ($io): bool {
      return $io->confirm($text, FALSE);
    };
    $say = function (string $text) use ($io): void {
      $io->text($text);
    };
    $done = function (string $text) use ($io): void {
      $io->success($text);
    };
    return $this->disconnect->command((string) $options['accounts'], $confirm, $say, $done) ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

}
