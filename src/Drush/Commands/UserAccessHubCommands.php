<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Drush\Commands;

use Drupal\useraccesshub\Disconnect;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Disconnects from User Access Hub, for Drush 13 (Drupal 11.0 to 11.x).
 *
 * Drupal's own CLI (dr, Drush 15) runs \Drupal\useraccesshub\Command\
 * DisconnectCommand instead; both call Disconnect::command().
 */
final class UserAccessHubCommands extends DrushCommands {

  public function __construct(
    private readonly Disconnect $disconnect,
  ) {
    parent::__construct();
  }

  /**
   * Creates the commands.
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('useraccesshub.disconnect'));
  }

  /**
   * Disconnect from User Access Hub, choosing what happens to linked accounts.
   *
   * @param array{accounts: string} $options
   *   The options.
   */
  #[CLI\Command(name: 'uah:disconnect')]
  #[CLI\Option(name: 'accounts', description: 'What happens to the accounts linked to the hub: keep (as normal accounts), block, or delete (content to Anonymous).', suggestedValues: Disconnect::ACCOUNTS)]
  #[CLI\Usage(name: 'drush uah:disconnect --accounts=block', description: 'Disconnect and block the linked accounts.')]
  public function disconnect(array $options = ['accounts' => 'keep']): int {
    $io = $this->io();
    return $this->disconnect->command((string) $options['accounts'], fn (string $text): bool => $io->confirm($text, FALSE), $io->text(...), $io->success(...)) ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

}
