<?php

/**
 * @file
 * Drush commands: drush uah-disconnect.
 */

/**
 * Implements hook_drush_command().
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
        'drush uah-disconnect --accounts=block' => 'Disconnect and block the linked accounts.',
      ],
      'core' => ['7'],
      'bootstrap' => DRUSH_BOOTSTRAP_DRUPAL_FULL,
    ],
  ];
}

/**
 * Runs uah-disconnect.
 *
 * @return bool
 *   Whether it disconnected.
 */
function drush_useraccesshub_uah_disconnect() {
  $accounts = (string) drush_get_option('accounts', 'keep');
  if (!in_array($accounts, ['keep', 'block', 'delete'], TRUE)) {
    return drush_set_error('USERACCESSHUB_ACCOUNTS', dt('--accounts is keep, block or delete.'));
  }
  $say = function ($text) {
    drush_print($text);
  };
  if (!useraccesshub_service('disconnect')->command($accounts, 'drush_confirm', $say)) {
    return drush_set_error('USERACCESSHUB_NOT_DISCONNECTED', dt('Not disconnected.'));
  }
  return TRUE;
}
