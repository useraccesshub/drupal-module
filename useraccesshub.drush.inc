<?php

/**
 * @file
 * The uah:disconnect command for Drush 8.
 *
 * Drush 9 and later run src/Commands/UserAccessHubCommands.php instead and
 * don't read this file.
 */

declare(strict_types=1);

/**
 * Implements hook_drush_command().
 *
 * @phpstan-return array<string, array<string, mixed>>
 */
function useraccesshub_drush_command() {
  return [
    'uah-disconnect' => [
      'description' => 'Disconnect from User Access Hub, choosing what happens to linked accounts.',
      'aliases' => ['uah:disconnect'],
      'options' => [
        'accounts' => 'What happens to the accounts linked to the hub: keep (as normal accounts), block, or delete (content to Anonymous).',
      ],
      'examples' => [
        'drush uah:disconnect --accounts=block' => 'Disconnect and block the linked accounts.',
      ],
      'core' => ['8+'],
      'bootstrap' => DRUSH_BOOTSTRAP_DRUPAL_FULL,
    ],
  ];
}

/**
 * Runs uah:disconnect.
 *
 * @return bool
 *   Whether it disconnected.
 */
function drush_useraccesshub_uah_disconnect() {
  $accounts = (string) drush_get_option('accounts', 'keep');
  $say = function (string $text) {
    drush_print($text);
  };
  $done = function (string $text) {
    drush_log($text, 'success');
  };
  $disconnected = \Drupal::service('useraccesshub.disconnect')->command($accounts, 'drush_confirm', $say, $done);
  if (!$disconnected) {
    return drush_set_error('USERACCESSHUB_NOT_DISCONNECTED', dt('Not disconnected.'));
  }
  return TRUE;
}
