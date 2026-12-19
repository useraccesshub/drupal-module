<?php

/**
 * @file
 * The settings tabs: Connection, Managed roles and Login.
 */

use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connect\ConnectFailed;
use Drupal\useraccesshub\Connect\Connector;

/**
 * Longest login session choices, in seconds.
 */
const USERACCESSHUB_LIFETIMES = [3600, 14400, 28800, 43200, 86400, 259200, 604800];

/**
 * After logging in, go to: a path on this site.
 */
const USERACCESSHUB_REDIRECT_PATTERN = '#^/(?![/\\\\])[^\\s]*$#';

/**
 * Form constructor: the Connection tab.
 */
function useraccesshub_connection_form($form, &$form_state) {
  $connection = useraccesshub_service('connection');
  $connector = useraccesshub_service('connector');
  _useraccesshub_admin_attach($form);
  $form['#attributes']['class'][] = 'useraccesshub-connection';
  if (!$connection->isProductionHub() && $_SERVER['REQUEST_METHOD'] === 'GET') {
    drupal_set_message(t('This site uses a non-production hub, @url, set with UAH_HUB_URL in settings.php. Remove it before going live.', [
      '@url' => $connection->hubUrl(),
    ]), 'warning', FALSE);
  }
  $origin = useraccesshub_origin();
  $status = $connector->status($origin);
  if ($status === 'connected') {
    return _useraccesshub_connection_connected($form, $origin);
  }
  $pending = $connector->pending($origin);
  if ($pending !== NULL) {
    return _useraccesshub_connection_waiting($form, $pending);
  }
  return $status === 'unregistered' ? _useraccesshub_connection_unregistered($form, $origin) : _useraccesshub_connection_not_connected($form, $origin);
}

/**
 * Not connected: what connecting does, and the button.
 */
function _useraccesshub_connection_not_connected(array $form, $origin) {
  $form['intro'] = [
    '#markup' => '<p>' . t('User Access Hub lets the people in your group log in here with their hub account, with the roles you choose. Nobody can log in through the hub until a group owner approves the connection and gives them access.') . '</p>',
  ];
  $form['details'] = _useraccesshub_details([
    [
      t('Site name'),
      t('@name (<a href="@change">Change</a>)<div class="description">From Site information. The owner can change it in the hub.</div>', [
        '@name' => variable_get('site_name', 'Drupal'),
        '@change' => url('admin/config/system/site-information'),
      ]),
    ],
    [t('This address'), check_plain($origin)],
  ]);
  $form['actions'] = ['#type' => 'actions'];
  $form['actions']['connect'] = [
    '#type' => 'submit',
    '#value' => t('Connect to User Access Hub'),
  ];
  $after = t("You'll go to User Access Hub, where a group owner logs in and approves. No passwords or keys are stored on this site.");
  if (useraccesshub_service('managed_roles')->ids() === []) {
    $after .= ' ' . t('No roles are ticked yet: choose which roles the hub may give on Managed roles, before or after connecting.');
  }
  $form['after'] = ['#markup' => '<p>' . $after . '</p>'];
  $form['automation'] = [
    '#markup' => '<p class="description">' . t('Setting up sites from a deployment script? <a href="@docs">Connect with the API instead</a> (<code>drush vset useraccesshub_site_id …</code>).', [
      '@docs' => 'https://docs.useraccesshub.com/guides/install/#connecting-from-a-deployment-script',
    ]) . '</p>',
  ];
  return $form;
}

/**
 * Waiting for approval, or declined.
 */
function _useraccesshub_connection_waiting(array $form, array $pending) {
  if ($pending['declined']) {
    $form['status'] = [
      '#markup' => '<div class="messages error">' . t('The connection was declined in User Access Hub.') . '</div>',
    ];
  }
  else {
    $form['heading'] = ['#markup' => '<h2>' . t('Waiting for approval') . '</h2>'];
    $form['intro'] = [
      '#markup' => '<p>' . t("A connection request was started @started. A group owner needs to log in to User Access Hub and approve it. It works until @expires, so there's time to buy credits first.", [
        '@started' => format_date($pending['started'], 'medium'),
        '@expires' => format_date($pending['expires'], 'medium'),
      ]) . '</p>',
    ];
  }
  $form['actions'] = ['#type' => 'actions'];
  if (!$pending['declined']) {
    $form['actions']['continue'] = [
      '#markup' => _useraccesshub_button(t('Continue in User Access Hub'), $pending['url']),
    ];
  }
  $form['actions']['connect'] = [
    '#type' => 'submit',
    '#value' => t('Start again'),
  ];
  if (!$pending['declined']) {
    $form['after'] = [
      '#markup' => '<p class="description">' . t('After that the request expires and you start again. Nothing is changed on this site until the owner approves.') . '</p>',
    ];
  }
  return $form;
}

/**
 * This address isn't one of the site's environments.
 */
function _useraccesshub_connection_unregistered(array $form, $origin) {
  $form['status'] = [
    '#markup' => '<div class="messages warning">' . t("This address isn't connected to User Access Hub. Logins through the hub are refused here.") . '</div>',
  ];
  $form['heading'] = ['#markup' => '<h2>' . t('Connect this environment') . '</h2>'];
  $form['intro'] = [
    '#markup' => '<p>' . t("This site has a User Access Hub site ID (@site), probably from a copy of its database, but %origin isn't one of its environments. Logins through the hub are refused here until it is.", [
      '@site' => useraccesshub_service('connection')->siteId(),
      '%origin' => $origin,
    ]) . '</p>',
  ];
  $form['actions'] = ['#type' => 'actions'];
  $form['actions']['connect'] = [
    '#type' => 'submit',
    '#value' => t('Connect this environment'),
  ];
  $form['actions'] += _useraccesshub_disconnect_link();
  $after = t("A group owner or one of the site's managers approves it in User Access Hub. Environments use no credits.");
  if (Checks::isLocal($origin)) {
    $after .= ' ' . t('Local addresses like this one are never contacted by the hub.');
  }
  $form['after'] = ['#markup' => '<p>' . $after . '</p>'];
  return $form;
}

/**
 * Connected: the connection, the checks.
 */
function _useraccesshub_connection_connected(array $form, $origin) {
  $checks = useraccesshub_service('checks');
  $connected = useraccesshub_service('settings')->get(Connector::STATE_CONNECTED, []);
  $connected = is_array($connected) ? $connected : [];
  $verified = $checks->verified($origin);
  if ($verified !== NULL) {
    $verification = t('Verified: the hub reached this address @time.', ['@time' => format_date($verified, 'medium')]);
  }
  elseif (Checks::isLocal($origin)) {
    $verification = t('Local addresses are never contacted by the hub.');
  }
  else {
    $verification = t('Not yet. The hub checks that it can reach this address.');
  }
  $form['heading'] = ['#markup' => '<h2>' . t('Connection') . '</h2>'];
  $rows = [
    [t('Status'), t('Connected')],
    [
      t('Site ID'),
      '<code class="useraccesshub-site-id">' . check_plain(useraccesshub_service('connection')->siteId()) . '</code> '
        . '<button type="button" class="useraccesshub-copy" hidden>' . t('Copy') . '</button>'
        . '<div class="description">' . t('Not a secret. Support may ask for it.') . '</div>',
    ],
    [t('This address'), check_plain($origin)],
    [t('Verified'), $verification],
  ];
  if (is_int($connected['connected'] ?? NULL)) {
    $rows[] = [t('Connected'), format_date($connected['connected'], 'medium')];
  }
  $form['connection'] = _useraccesshub_details($rows);
  if (is_string($connected['hub_url'] ?? NULL)) {
    $form['hub'] = [
      '#markup' => '<p>' . _useraccesshub_button(t('Open this site in User Access Hub'), $connected['hub_url']) . '</p>',
    ];
  }
  $ran = $checks->lastRun();
  $form['checks_heading'] = ['#markup' => '<h2>' . t('Checks') . '</h2>'];
  $form['checks_intro'] = [
    '#markup' => '<p>' . t('This site checks its own connection every hour, on cron. !last The results are also on the <a href="@status">Status report</a>.', [
      '!last' => $ran === NULL ? t('They have not run yet.') : t('Last run @time.', ['@time' => format_date($ran, 'medium')]),
      '@status' => url('admin/reports/status'),
    ]) . '</p>',
  ];
  $rows = [];
  foreach ($checks->results() as $result) {
    $value = '<strong class="useraccesshub-check useraccesshub-check--' . $result['level'] . '">' . $result['value'] . '</strong>';
    if ($result['description'] !== NULL) {
      $value .= '<div class="description">' . $result['description'] . '</div>';
    }
    $rows[] = [$result['title'], $value];
  }
  $form['checks'] = _useraccesshub_details($rows);
  $form['actions'] = ['#type' => 'actions'];
  $form['actions']['run'] = [
    '#type' => 'submit',
    '#value' => t('Run checks now'),
    '#submit' => ['useraccesshub_connection_form_run_checks'],
  ];
  $form['actions'] += _useraccesshub_disconnect_link();
  return $form;
}

/**
 * Form submission handler: Connect, Start again, Connect this environment.
 */
function useraccesshub_connection_form_submit($form, &$form_state) {
  $url = useraccesshub_service('connector')->start((int) $GLOBALS['user']->uid, useraccesshub_origin());
  $form_state['redirect'] = $url;
}

/**
 * Form submission handler: Run checks now.
 */
function useraccesshub_connection_form_run_checks($form, &$form_state) {
  $checks = useraccesshub_service('checks');
  $checks->run();
  switch (Checks::worst($checks->results())) {
    case 'ok':
      drupal_set_message(t('All checks passed.'));
      break;

    case 'warning':
      drupal_set_message(t('The checks finished with warnings.'), 'warning');
      break;

    default:
      drupal_set_message(t('Some checks failed.'), 'error');
      break;
  }
}

/**
 * Page callback: the hub sends the admin back here after approving.
 */
function useraccesshub_connect_callback() {
  try {
    $result = useraccesshub_service('connector')->finish((int) $GLOBALS['user']->uid, drupal_get_query_parameters());
    // Fetch the keys and check the clock straight away.
    useraccesshub_service('checks')->run();
    drupal_set_message($result['environment']
      ? t('This environment is connected. People assigned to the site can log in here. <a href="@hub">Open this site in User Access Hub →</a>', ['@hub' => $result['hub_url']])
      : t("Connected. Nobody can log in through the hub until they're given access. <a href=\"@hub\">Give people access in User Access Hub →</a>", ['@hub' => $result['hub_url']]));
  }
  catch (ConnectFailed $e) {
    drupal_set_message(check_plain($e->getMessage()), 'error');
  }
  drupal_goto('admin/config/people/useraccesshub');
}

/**
 * Form constructor: the Managed roles tab.
 */
function useraccesshub_roles_form($form, &$form_state) {
  $managedRoles = useraccesshub_service('managed_roles');
  _useraccesshub_admin_attach($form);
  $form['lock'] = [
    '#markup' => '<p>' . t("The hub can only give the roles ticked here, and only this site can change the list. Someone who takes over a hub account still can't give themselves a role that isn't ticked.") . '</p>',
  ];
  $options = [];
  foreach ($managedRoles->available() as $rid => $name) {
    $options[$rid] = t('@name <code>@rid</code>', ['@name' => $name, '@rid' => $rid]);
  }
  $read = $managedRoles->lastRead();
  $form['useraccesshub_roles'] = [
    '#type' => 'checkboxes',
    '#title' => t('Roles the hub may give'),
    '#options' => $options,
    '#default_value' => $managedRoles->ids(),
    '#field_prefix' => '<p>' . t('Check what each role can do on <a href="@permissions">Permissions</a> before ticking it. Anyone given a role that can administer users, roles or permissions can change this list and give themselves more.', [
      '@permissions' => url('admin/people/permissions'),
    ]) . '</p>',
    '#description' => t("Authenticated user and Anonymous user can't be managed. The hub knows each role by its number. Changes apply here straight away. The hub reads this list once a day, or when someone clicks Read roles now in the hub (@read). People who already have a role you untick keep it; the hub just stops giving it.", [
      '@read' => $read === NULL ? t('not read yet') : t('last read @time', ['@time' => format_date($read, 'medium')]),
    ]),
  ];
  if ($options === []) {
    $form['useraccesshub_roles']['#description'] = t('This site has no roles the hub could give yet. <a href="@roles">Add a role</a> first.', [
      '@roles' => url('admin/people/permissions/roles'),
    ]);
  }
  $form['actions'] = ['#type' => 'actions'];
  $form['actions']['submit'] = ['#type' => 'submit', '#value' => t('Save configuration')];
  return $form;
}

/**
 * Form submission handler for useraccesshub_roles_form().
 */
function useraccesshub_roles_form_submit($form, &$form_state) {
  $ticked = array_filter((array) $form_state['values']['useraccesshub_roles']);
  useraccesshub_service('settings')->set('roles', array_values(array_map('strval', array_keys($ticked))));
  drupal_set_message(t('The configuration options have been saved.'));
}

/**
 * Form constructor: the Login tab.
 */
function useraccesshub_login_form($form, &$form_state) {
  $settings = useraccesshub_service('settings');
  _useraccesshub_admin_attach($form);
  $form['hub'] = ['#type' => 'fieldset', '#title' => t('Logging in through the hub')];
  $options = [];
  foreach (USERACCESSHUB_LIFETIMES as $seconds) {
    $label = $seconds < 86400
      ? format_plural(intdiv($seconds, 3600), '1 hour', '@count hours')
      : format_plural(intdiv($seconds, 86400), '1 day', '@count days');
    $options[$seconds] = $seconds === 43200 ? t('@label (default)', ['@label' => $label]) : $label;
  }
  $form['hub']['session_lifetime'] = [
    '#type' => 'select',
    '#title' => t('Longest login session'),
    '#options' => $options,
    '#default_value' => useraccesshub_session_lifetime(),
    '#description' => t("People are logged out after this and log in through the hub again. It's also the longest someone removed in the hub could stay logged in if the hub can't reach this site."),
  ];
  $form['hub']['redirect'] = [
    '#type' => 'textfield',
    '#title' => t('After logging in, go to'),
    '#default_value' => $settings->string('redirect') ?: '/user',
    '#required' => TRUE,
    '#size' => 40,
    '#maxlength' => 255,
    '#description' => t('A path on this site, starting with /. Used when someone logs in from the login page or from Open site in the hub; logging in from a particular page goes back to that page.'),
  ];
  $form['actions'] = ['#type' => 'actions'];
  $form['actions']['submit'] = ['#type' => 'submit', '#value' => t('Save configuration')];
  $form['page'] = [
    '#markup' => '<h2>' . t('The login page') . '</h2><p>' . t('The login page and the login block show <em>Log in with User Access Hub</em> above the username and password form. Accounts linked to the hub can only log in through the hub; other accounts log in with their password as before. <a href="@login">See the login page</a>', [
      '@login' => url('user/login'),
    ]) . '</p>',
    '#weight' => 100,
  ];
  $form['break_glass'] = [
    '#markup' => '<h2>' . t("If the hub can't be used") . '</h2><p>' . t('An administrator with command-line access can create a one-time login link for any account:') . '</p>'
      . '<pre>drush uli ' . check_plain(escapeshellarg($GLOBALS['user']->name)) . '</pre>'
      . '<p>' . t("Drupal's one-time links work once. The session lasts at most 1 hour for accounts linked to the hub, and is marked as break-glass in Recent log messages. It works even when the hub is down or the group is paused.") . '</p>',
    '#weight' => 101,
  ];
  return $form;
}

/**
 * Form validation handler for useraccesshub_login_form().
 */
function useraccesshub_login_form_validate($form, &$form_state) {
  if (!in_array((int) $form_state['values']['session_lifetime'], USERACCESSHUB_LIFETIMES, TRUE)) {
    form_set_error('session_lifetime', t('Choose one of the session lengths listed.'));
  }
  if (!preg_match(USERACCESSHUB_REDIRECT_PATTERN, trim((string) $form_state['values']['redirect']))) {
    form_set_error('redirect', t('A path on this site, starting with a single /, like /user.'));
  }
}

/**
 * Form submission handler for useraccesshub_login_form().
 */
function useraccesshub_login_form_submit($form, &$form_state) {
  $settings = useraccesshub_service('settings');
  $settings->set('session_lifetime', (int) $form_state['values']['session_lifetime']);
  $settings->set('redirect', trim((string) $form_state['values']['redirect']));
  drupal_set_message(t('The configuration options have been saved.'));
}

/**
 * Adds the settings pages' CSS and copy button.
 */
function _useraccesshub_admin_attach(array &$form) {
  $path = drupal_get_path('module', 'useraccesshub');
  $form['#attached']['css'][] = $path . '/css/useraccesshub.admin.css';
  $form['#attached']['js'][] = $path . '/js/useraccesshub.copy.js';
}

/**
 * A link that looks like a button.
 *
 * @param string $title
 *   The text, already safe.
 * @param string $path
 *   A path on this site, or a URL.
 * @param string $class
 *   Another class, if any.
 */
function _useraccesshub_button($title, $path, $class = '') {
  return l($title, $path, [
    'attributes' => ['class' => array_filter(['button', $class])],
    'external' => url_is_external($path),
    'html' => TRUE,
  ]);
}

/**
 * A two-column table of label and value.
 *
 * @param array $rows
 *   Each a label and an HTML value.
 */
function _useraccesshub_details(array $rows) {
  $table = [];
  foreach ($rows as $row) {
    $table[] = [['data' => $row[0], 'header' => TRUE], $row[1]];
  }
  return [
    '#theme' => 'table',
    '#rows' => $table,
    '#attributes' => ['class' => ['useraccesshub-details']],
  ];
}

/**
 * The Disconnect button, to its confirmation page, once there is one.
 */
function _useraccesshub_disconnect_link() {
  if (!menu_get_item('admin/config/people/useraccesshub/disconnect')) {
    return [];
  }
  return [
    'disconnect' => [
      '#markup' => _useraccesshub_button(t('Disconnect'), 'admin/config/people/useraccesshub/disconnect', 'useraccesshub-danger'),
    ],
  ];
}

/**
 * Form constructor: Disconnect, with what happens to the linked accounts.
 */
function useraccesshub_disconnect_form($form, &$form_state) {
  if (useraccesshub_service('connection')->siteId() === NULL) {
    $form['not_connected'] = ['#markup' => '<p>' . t("This site isn't connected to User Access Hub.") . '</p>'];
    $form['back'] = ['#markup' => l(t('Back to Connection'), 'admin/config/people/useraccesshub')];
    return $form;
  }
  $form = useraccesshub_disconnect_question($form, useraccesshub_service('disconnect')->linked());
  $form['after'] = [
    '#theme' => 'item_list',
    '#items' => [
      t('The site ID is removed, so nobody can log in through the hub here.'),
      t('Managed roles and login settings are kept in case you connect again.'),
      t('The hub notices at its next check and shows the site as disconnected. To stop paying for it, a group owner removes it in User Access Hub.'),
    ],
    '#weight' => 50,
  ];
  return confirm_form(
    $form,
    t('Disconnect from User Access Hub?'),
    'admin/config/people/useraccesshub',
    ' ',
    t('Disconnect'),
    t('Cancel')
  );
}

/**
 * Form submission handler for useraccesshub_disconnect_form().
 */
function useraccesshub_disconnect_form_submit($form, &$form_state) {
  $disconnect = useraccesshub_service('disconnect');
  $choice = $form_state['values']['useraccesshub_accounts'] ?? 'keep';
  $disconnect->queueDelete($disconnect->disconnect(in_array($choice, ['keep', 'block', 'delete'], TRUE) ? $choice : 'keep'));
  drupal_set_message(t('Disconnected from User Access Hub.'));
  $form_state['redirect'] = 'admin/config/people/useraccesshub';
}

/**
 * The question: what happens to the linked accounts.
 *
 * @param array $form
 *   The form to add it to.
 * @param array $linked
 *   From Disconnect::linked().
 */
function useraccesshub_disconnect_question(array $form, array $linked) {
  $count = count($linked['active']);
  if ($count === 0 && $linked['blocked'] === []) {
    $form['useraccesshub_accounts'] = ['#type' => 'value', '#value' => 'keep'];
    return $form;
  }
  $form['useraccesshub_accounts'] = [
    '#type' => 'radios',
    '#title' => t('What should happen to the @count accounts linked to the hub?', ['@count' => $count]),
    '#default_value' => 'keep',
    '#options' => [
      'keep' => t('Keep them as normal accounts'),
      'block' => t('Block them'),
      'delete' => t('Delete them'),
    ],
    'keep' => ['#description' => t('They keep their roles and content. Their passwords are random, so each person uses <em>Request new password</em> on the login page to set one.')],
    'block' => ['#description' => t("They can't log in until an administrator unblocks them in People. Their content stays as it is.")],
    'delete' => ['#description' => t("Their content is kept and attributed to Anonymous, as with Drupal's own <em>Delete the account and make its content belong to the Anonymous user</em>.")],
  ];
  if ($count > 0) {
    $form['useraccesshub_list'] = [
      '#type' => 'fieldset',
      '#title' => t('Show the @count accounts', ['@count' => $count]),
      '#collapsible' => TRUE,
      '#collapsed' => TRUE,
      'names' => ['#markup' => check_plain(implode(', ', $linked['active']))],
    ];
  }
  $notes = [];
  if ($linked['blocked'] !== []) {
    $notes[] = t('@names, which the hub blocked, stays blocked. It is deleted if you choose <em>Delete them</em>.', ['@names' => implode(', ', $linked['blocked'])]);
  }
  if ($linked['spared'] !== []) {
    $notes[] = t("@names (your own account, or the site's first account) is kept as a normal account whatever you choose.", ['@names' => implode(', ', $linked['spared'])]);
  }
  if ($notes !== []) {
    $form['useraccesshub_notes'] = ['#theme' => 'item_list', '#items' => $notes];
  }
  return $form;
}
