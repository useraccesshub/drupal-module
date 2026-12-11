<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Command;

use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\useraccesshub\Disconnect;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Disconnects from User Access Hub, for Drupal's own CLI (dr, Drush 15).
 *
 * Drupal 11.4 and later find it here. On older cores Drush 13 runs the
 * same thing from Drush\Commands\UserAccessHubCommands.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Disconnect this site from User Access Hub, choosing what happens to the accounts linked to it.',
  usages: ['--accounts=keep', '--accounts=block', '--accounts=delete'],
)]
final class DisconnectCommand {

  use StringTranslationTrait;

  public const string NAME = 'uah:disconnect';

  public function __construct(
    private readonly Disconnect $disconnect,
  ) {}

  /**
   * Runs the command.
   */
  public function __invoke(
    InputInterface $input,
    OutputInterface $output,
    #[Option('What happens to the accounts linked to the hub: keep (as normal accounts), block, or delete (content to Anonymous).', suggestedValues: Disconnect::ACCOUNTS)]
    string $accounts = 'keep',
  ): int {
    $io = new SymfonyStyle($input, $output);
    return $this->disconnect->command($accounts, fn (string $text): bool => $io->confirm($text, FALSE), $io->text(...), $io->success(...)) ? Command::SUCCESS : Command::FAILURE;
  }

}
