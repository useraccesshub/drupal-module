<?php

/**
 * @file
 * Logging in through the hub, and the endpoints the hub calls.
 */

use Drupal\useraccesshub\Jwt\TokenVerifier;
use Drupal\useraccesshub\SignIn;
use Drupal\useraccesshub\SignInRefused;

/**
 * Page callback: starts a login, sending the browser to the hub.
 */
function useraccesshub_sso_start() {
  drupal_page_is_cacheable(FALSE);
  $signIn = useraccesshub_service('sign_in');
  $returnTo = $_GET['return_to'] ?? NULL;
  if (user_is_logged_in()) {
    _useraccesshub_goto_local($signIn->returnTo($returnTo));
  }
  try {
    $start = $signIn->start(useraccesshub_origin(), $returnTo);
  }
  catch (SignInRefused $e) {
    _useraccesshub_refused($e);
  }
  _useraccesshub_state_cookie($start['state'], $start['expires']);
  unset($_GET['destination']);
  drupal_goto($start['url'], ['external' => TRUE]);
}

/**
 * Page callback: the hub posts the token here.
 */
function useraccesshub_sso() {
  drupal_page_is_cacheable(FALSE);
  global $user;
  try {
    $result = useraccesshub_service('sign_in')->finish(
      useraccesshub_origin(),
      $_POST['state'] ?? NULL,
      $_COOKIE[SignIn::COOKIE] ?? NULL,
      $_POST['token'] ?? NULL
    );
  }
  catch (SignInRefused $e) {
    _useraccesshub_state_cookie('', 1);
    _useraccesshub_refused($e);
  }
  $sessions = useraccesshub_service('sessions');
  if ($user->uid && (int) $user->uid !== (int) $result['account']->uid) {
    $sessions->logout();
  }
  $sessions->login($result['account']);
  // Mark the session as created by the hub, for the session guard.
  $_SESSION[SignIn::SESSION_KEY] = [
    'sso' => useraccesshub_service('clock')->getCurrentTime(),
    'sub' => $result['sub'],
    // On the hub's clock, for the emergency stop.
    'iat' => $result['iat'],
  ];
  watchdog('useraccesshub', 'Logged in @name (uid @uid) through User Access Hub.', [
    '@name' => $result['account']->name,
    '@uid' => $result['account']->uid,
  ], WATCHDOG_NOTICE);
  _useraccesshub_state_cookie('', 1);
  _useraccesshub_goto_local($result['return_to']);
}

/**
 * Back to the login page with the reason.
 */
function _useraccesshub_refused(SignInRefused $e) {
  drupal_set_message(t("You weren't logged in. @reason", ['@reason' => $e->getMessage()]), 'error');
  watchdog('useraccesshub', 'Login through User Access Hub refused (@reason).', ['@reason' => $e->reason], WATCHDOG_NOTICE);
  unset($_GET['destination']);
  drupal_goto('user/login');
}

/**
 * Goes to a path on this site, like /node/1?page=2.
 */
function _useraccesshub_goto_local($path) {
  $parsed = drupal_parse_url(ltrim($path, '/'));
  unset($_GET['destination']);
  drupal_goto($parsed['path'] === '' ? '<front>' : $parsed['path'], [
    'query' => $parsed['query'],
    'fragment' => $parsed['fragment'],
  ]);
}

/**
 * Sets, or with an empty value clears, the state cookie.
 *
 * SameSite=None, so the hub's cross-site POST carries it; only sent to the
 * SSO endpoint. PHP 7.0's setcookie() can't set SameSite.
 */
function _useraccesshub_state_cookie($value, $expires) {
  $cookie = SignIn::COOKIE . '=' . rawurlencode($value)
    . '; expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT'
    . '; path=' . SignIn::SSO_PATH
    . '; secure; HttpOnly; SameSite=None';
  // Not drupal_add_http_header(): that would replace the session cookie.
  header('Set-Cookie: ' . $cookie, FALSE);
}

/**
 * Page callback: an endpoint the hub calls, answered in JSON.
 *
 * @param string $message
 *   The endpoint: verify, roles, notify, packages or logout.
 */
function useraccesshub_api($message) {
  drupal_page_is_cacheable(FALSE);
  list($status, $body) = useraccesshub_service('spoke_api')->handle(TokenVerifier::currentRequest(), $message);
  $reasons = [
    200 => 'OK',
    400 => 'Bad Request',
    401 => 'Unauthorized',
    405 => 'Method Not Allowed',
    409 => 'Conflict',
    413 => 'Payload Too Large',
  ];
  drupal_add_http_header('Status', $status . ' ' . $reasons[$status]);
  drupal_add_http_header('Cache-Control', 'no-store');
  if ($status === 405) {
    drupal_add_http_header('Allow', 'POST');
  }
  drupal_json_output($body);
  drupal_exit();
}
