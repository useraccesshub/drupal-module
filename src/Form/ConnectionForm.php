<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Form;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Messages;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Connection tab (sso-protocol.md §15, mockups/spoke/drupal-*.html).
 *
 * One of four states: not connected, waiting for approval (or declined),
 * connected with the checks, and this address isn't connected. The last
 * two link to Disconnect.
 */
final class ConnectionForm extends FormBase {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  protected $connection;

  /**
   * The connector.
   *
   * @var \Drupal\useraccesshub\Connect\Connector
   */
  protected $connector;

  /**
   * The checks.
   *
   * @var \Drupal\useraccesshub\Checks
   */
  protected $checks;

  /**
   * The state.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * Messages for the person.
   *
   * @var \Drupal\useraccesshub\Messages
   */
  protected $messages;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  public function __construct(Connection $connection, Connector $connector, Checks $checks, StateInterface $state, DateFormatterInterface $dateFormatter, Messages $messages) {
    $this->messages = $messages;
    $this->connection = $connection;
    $this->connector = $connector;
    $this->checks = $checks;
    $this->state = $state;
    $this->dateFormatter = $dateFormatter;
  }

  /**
   * {@inheritdoc}
   *
   * @return static
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('useraccesshub.connection'),
      $container->get('useraccesshub.connector'),
      $container->get('useraccesshub.checks'),
      $container->get('state'),
      $container->get('date.formatter'),
      $container->get('useraccesshub.messages')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'useraccesshub_connection';
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   * @phpstan-return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'useraccesshub/admin';
    $form['#attributes']['class'][] = 'useraccesshub-connection';
    if (!$this->connection->isProductionHub() && !$form_state->isRebuilding() && $this->getRequest()->isMethod('GET')) {
      $this->messages->warning($this->t('This site uses a non-production hub, @url, set with UAH_HUB_URL in settings.php. Remove it before going live.', [
        '@url' => $this->connection->hubUrl(),
      ]));
    }

    $origin = $this->getRequest()->getSchemeAndHttpHost();
    $status = $this->connector->status($origin);
    if ($status === 'connected') {
      return $this->connected($form, $origin);
    }
    $pending = $this->connector->pending($origin);
    if ($pending !== NULL) {
      return $this->waiting($form, $pending);
    }
    return $status === 'unregistered' ? $this->unregistered($form, $origin) : $this->notConnected($form, $origin);
  }

  /**
   * Not connected: what connecting does, and the button.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param string $origin
   *   This address.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function notConnected(array $form, string $origin): array {
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('User Access Hub lets the people in your group log in here with their hub account, with the roles you choose. Nobody can log in through the hub until a group owner approves the connection and gives them access.'),
    ];
    $form['details'] = $this->table([
      [
        $this->t('Site name'),
        $this->t('@name (<a href=":change">Change</a>)<div class="description">From Basic site settings. The owner can change it in the hub.</div>', [
          '@name' => $this->config('system.site')->get('name'),
          ':change' => Url::fromRoute('system.site_information_settings')->toString(),
        ]),
      ],
      [$this->t('This address'), $origin],
    ]);
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['connect'] = [
      '#type' => 'submit',
      '#value' => $this->t('Connect to User Access Hub'),
      '#button_type' => 'primary',
    ];
    $after = $this->t("You'll go to User Access Hub, where a group owner logs in and approves. No passwords or keys are stored on this site.");
    $roles = $this->config('useraccesshub.settings')->get('roles');
    if (!is_array($roles) || $roles === []) {
      $after .= ' ' . $this->t('No roles are ticked yet: choose which roles the hub may give on Managed roles, before or after connecting.');
    }
    $form['after'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => $after];
    $form['automation'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['description']],
      '#value' => $this->t('Setting up sites from a deployment script? <a href=":docs">Connect with the API instead</a> (<code>drush config:set useraccesshub.settings site_id …</code>).', [
        ':docs' => 'https://docs.useraccesshub.com/guides/install/#connecting-from-a-deployment-script',
      ]),
    ];
    return $form;
  }

  /**
   * Waiting for approval, or declined.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param array{state: string, url: string, origin: string, started: int, expires: int, declined: bool} $pending
   *   The request.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function waiting(array $form, array $pending): array {
    if ($pending['declined']) {
      $form['status'] = [
        '#theme' => 'status_messages',
        '#message_list' => ['error' => [$this->t('The connection was declined in User Access Hub.')]],
        '#status_headings' => ['error' => $this->t('Error message')],
      ];
    }
    else {
      $form['heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Waiting for approval')];
      $form['intro'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t("A connection request was started @started. A group owner needs to log in to User Access Hub and approve it. It works until @expires, so there's time to buy credits first.", [
          '@started' => $this->dateFormatter->format($pending['started'], 'medium'),
          '@expires' => $this->dateFormatter->format($pending['expires'], 'medium'),
        ]),
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    if (!$pending['declined']) {
      $form['actions']['continue'] = [
        '#type' => 'link',
        '#title' => $this->t('Continue in User Access Hub'),
        '#url' => Url::fromUri($pending['url']),
        '#attributes' => ['class' => ['button', 'button--primary']],
      ];
    }
    $form['actions']['connect'] = [
      '#type' => 'submit',
      '#value' => $this->t('Start again'),
      '#button_type' => $pending['declined'] ? 'primary' : '',
    ];
    if (!$pending['declined']) {
      $form['after'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['description']],
        '#value' => $this->t('After that the request expires and you start again. Nothing is changed on this site until the owner approves.'),
      ];
    }
    return $form;
  }

  /**
   * This address isn't one of the site's environments.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param string $origin
   *   This address.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function unregistered(array $form, string $origin): array {
    $form['status'] = [
      '#theme' => 'status_messages',
      '#message_list' => ['warning' => [$this->t("This address isn't connected to User Access Hub. Logins through the hub are refused here.")]],
      '#status_headings' => ['warning' => $this->t('Warning message')],
    ];
    $form['heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Connect this environment')];
    $form['intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t("This site has a User Access Hub site ID (@site), probably from a copy of its database or config, but %origin isn't one of its environments. Logins through the hub are refused here until it is.", [
        '@site' => $this->connection->siteId(),
        '%origin' => $origin,
      ]),
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['connect'] = [
      '#type' => 'submit',
      '#value' => $this->t('Connect this environment'),
      '#button_type' => 'primary',
    ];
    $form['actions']['disconnect'] = $this->disconnectLink();
    $after = $this->t("A group owner or one of the site's managers approves it in User Access Hub. Environments use no credits.");
    if (Checks::isLocal($origin)) {
      $after .= ' ' . $this->t('Local addresses like this one are never contacted by the hub.');
    }
    $form['after'] = ['#type' => 'html_tag', '#tag' => 'p', '#value' => $after];
    return $form;
  }

  /**
   * Connected: the connection, the checks.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param string $origin
   *   This address.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function connected(array $form, string $origin): array {
    $connected = $this->state->get(Connector::STATE_CONNECTED, []);
    $connected = is_array($connected) ? $connected : [];
    $verified = $this->checks->verified($origin);
    if ($verified !== NULL) {
      $verification = $this->t('Verified: the hub reached this address @time.', ['@time' => $this->dateFormatter->format($verified, 'medium')]);
    }
    elseif (Checks::isLocal($origin)) {
      $verification = $this->t('Local addresses are never contacted by the hub.');
    }
    else {
      $verification = $this->t('Not yet. The hub checks that it can reach this address.');
    }

    $form['heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Connection')];
    $rows = [
      [$this->t('Status'), $this->t('Connected')],
      [
        $this->t('Site ID'),
        [
          'data' => [
            'id' => ['#markup' => '<code class="useraccesshub-site-id">' . $this->connection->siteId() . '</code> '],
            'copy' => [
              '#type' => 'html_tag',
              '#tag' => 'button',
              '#value' => $this->t('Copy'),
              '#attributes' => [
                'type' => 'button',
                'class' => ['button', 'button--small', 'useraccesshub-copy'],
                'hidden' => 'hidden',
              ],
            ],
            'note' => ['#markup' => '<div class="description">' . $this->t('Not a secret. Support may ask for it.') . '</div>'],
          ],
        ],
      ],
      [$this->t('This address'), $origin],
      [$this->t('Verified'), $verification],
    ];
    if (is_int($connected['connected'] ?? NULL)) {
      $rows[] = [$this->t('Connected'), $this->dateFormatter->format($connected['connected'], 'medium')];
    }
    $form['connection'] = $this->table($rows);
    if (is_string($connected['hub_url'] ?? NULL)) {
      $form['hub'] = [
        '#type' => 'link',
        '#title' => $this->t('Open this site in User Access Hub'),
        '#url' => Url::fromUri($connected['hub_url']),
        '#attributes' => ['class' => ['button']],
      ];
    }

    $ran = $this->checks->lastRun();
    $form['checks_heading'] = ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('Checks')];
    $form['checks_intro'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t('This site checks its own connection every hour, on cron. @last The results are also on the <a href=":status">Status report</a>.', [
        '@last' => $ran === NULL ? $this->t('They have not run yet.') : $this->t('Last run @time.', ['@time' => $this->dateFormatter->format($ran, 'medium')]),
        ':status' => Url::fromRoute('system.status')->toString(),
      ]),
    ];
    $rows = [];
    foreach ($this->checks->results() as $name => $result) {
      $value = '<strong class="useraccesshub-check useraccesshub-check--' . $result['level'] . '">' . $result['value'] . '</strong>';
      if ($result['description'] !== NULL) {
        $value .= '<div class="description">' . $result['description'] . '</div>';
      }
      $rows[$name] = [$result['title'], ['data' => ['#markup' => $value]]];
    }
    $form['checks'] = $this->table($rows);
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['run'] = [
      '#type' => 'submit',
      '#value' => $this->t('Run checks now'),
      '#submit' => ['::runChecks'],
    ];
    $form['actions']['disconnect'] = $this->disconnectLink();
    return $form;
  }

  /**
   * The Disconnect button, to its confirmation page.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function disconnectLink(): array {
    return [
      '#type' => 'link',
      '#title' => $this->t('Disconnect'),
      '#url' => Url::fromRoute('useraccesshub.disconnect'),
      '#attributes' => ['class' => ['button', 'button--danger']],
    ];
  }

  /**
   * A two-column table of label and value.
   *
   * @param array<int|string, array{0: mixed, 1: mixed}> $rows
   *   The rows.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function table(array $rows): array {
    $table = ['#type' => 'table', '#attributes' => ['class' => ['useraccesshub-details']]];
    foreach ($rows as $key => list($label, $value)) {
      $table[$key]['label'] = ['#markup' => (string) $label, '#wrapper_attributes' => ['header' => TRUE]];
      $table[$key]['value'] = is_array($value) ? $value['data'] : ['#markup' => (string) $value];
    }
    return $table;
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $url = $this->connector->start($this->currentUser(), $this->getRequest());
    $form_state->setResponse(new TrustedRedirectResponse($url));
  }

  /**
   * Run checks now.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function runChecks(array &$form, FormStateInterface $form_state) {
    $this->checks->run();
    $worst = Checks::worst($this->checks->results());
    switch ($worst) {
      case 'ok':
        $this->messages->status($this->t('All checks passed.'));
        break;

      case 'warning':
        $this->messages->warning($this->t('The checks finished with warnings.'));
        break;

      default:
        $this->messages->error($this->t('Some checks failed.'));
        break;
    }
  }

}
