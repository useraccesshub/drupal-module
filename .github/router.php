<?php

/**
 * @file
 * A router for PHP's built-in server, for CI: as .htaccess's rewrite.
 *
 * Files are served as they are; any other path goes to index.php with the
 * path in q. Without it, Drupal 7 reads a one-part path such as /user as
 * the front page: the server's PHP_SELF ends in it.
 */

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path)) {
  return FALSE;
}
$_GET['q'] = ltrim(urldecode($path), '/');
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
require __DIR__ . '/index.php';
