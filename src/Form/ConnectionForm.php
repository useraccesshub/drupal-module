<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;
use Drupal\useraccesshub\Connect\Connector;
use Drupal\useraccesshub\Connection;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Connection tab: connect this site to User Access Hub.
 *
 * Minimal for now: not connected, connected, and this address isn't
 * connected (#7). The waiting, checks and disconnect states come with #8.
 */
final class ConnectionForm extends FormBase {

  public function __construct(
    protected Connection $connection,
    protected Connector $connector,
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('useraccesshub.connection'),
      $container->get('useraccesshub.connector'),
      $container->get('state'),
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
    $origin = $this->getRequest()->getSchemeAndHttpHost();
    $status = $this->connector->status($origin);
    if ($status === 'unregistered') {
      $form['status'] = [
        '#type' => 'item',
        '#title' => $this->t("This address isn't connected"),
        '#markup' => '<p>' . $this->t('This site is connected to User Access Hub as @site, but not at %origin. That happens when the database or configuration was copied from another environment. Nobody can log in here through the hub until this environment is connected.', [
          '@site' => $this->connection->siteId(),
          '%origin' => $origin,
        ]) . '</p><p>' . $this->t("An owner of the site's group, or one of its site managers, approves it in User Access Hub.") . '</p>',
      ];
      $form['actions'] = ['#type' => 'actions'];
      $form['actions']['connect'] = [
        '#type' => 'submit',
        '#value' => $this->t('Connect this environment'),
        '#button_type' => 'primary',
      ];
      return $form;
    }
    if ($status === 'connected') {
      $connected = $this->state->get(Connector::STATE_CONNECTED, []);
      $form['status'] = [
        '#type' => 'item',
        '#title' => $this->t('Connected'),
        '#markup' => $this->t('Site ID: @site', ['@site' => $this->connection->siteId()]),
      ];
      if (is_array($connected) && is_string($connected['hub_url'] ?? NULL)) {
        $form['hub'] = [
          '#type' => 'link',
          '#title' => $this->t('Open this site in User Access Hub'),
          '#url' => Url::fromUri($connected['hub_url']),
        ];
      }
      return $form;
    }

    $form['intro'] = [
      '#markup' => '<p>' . $this->t('Connecting lets the people you give access in User Access Hub log in here, with the roles you allow on the Managed roles tab. The hub will show this site as %name.', [
        '%name' => $this->config('system.site')->get('name'),
      ]) . '</p>',
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['connect'] = [
      '#type' => 'submit',
      '#value' => $this->t('Connect to User Access Hub'),
      '#button_type' => 'primary',
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $url = $this->connector->start($this->currentUser(), $this->getRequest());
    $form_state->setResponse(new TrustedRedirectResponse($url));
  }

}
