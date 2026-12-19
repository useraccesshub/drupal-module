<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\useraccesshub\Checks;
use Drupal\useraccesshub\Connect\ConnectFailed;
use Drupal\useraccesshub\Connect\Connector;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Where the hub sends the browser back after approval: /useraccesshub/connect.
 */
final class ConnectCallbackController extends ControllerBase {

  /**
   * The connector.
   *
   * @var \Drupal\useraccesshub\Connect\Connector
   */
  private $connector;

  /**
   * The checks.
   *
   * @var \Drupal\useraccesshub\Checks
   */
  private $checks;

  public function __construct(Connector $connector, Checks $checks) {
    $this->connector = $connector;
    $this->checks = $checks;
  }

  /**
   * {@inheritdoc}
   *
   * @return static
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('useraccesshub.connector'), $container->get('useraccesshub.checks'));
  }

  /**
   * Finishes connecting, then returns to the Connection tab.
   */
  public function callback(Request $request): RedirectResponse {
    try {
      $result = $this->connector->finish($this->currentUser(), $request);
      // Fetch the keys and check the clock straight away.
      $this->checks->run();
      $this->messenger()->addStatus($result['environment']
        ? $this->t('This environment is connected. People assigned to the site can log in here. <a href=":hub">Open this site in User Access Hub →</a>', [':hub' => $result['hub_url']])
        : $this->t('Connected. Nobody can log in through the hub until they\'re given access. <a href=":hub">Give people access in User Access Hub →</a>', [':hub' => $result['hub_url']]));
    }
    catch (ConnectFailed $e) {
      $this->messenger()->addError($e->getMessage());
    }
    return new RedirectResponse(Url::fromRoute('useraccesshub.settings')->toString());
  }

}
