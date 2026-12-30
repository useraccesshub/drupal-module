<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Url;
use Drupal\useraccesshub\Sessions;
use Drupal\useraccesshub\SignIn;
use Drupal\useraccesshub\SignInRefused;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The start URL (/spoke/login) and the SSO endpoint (/spoke/sso).
 */
final class SignInController extends ControllerBase {

  /**
   * The sign in.
   *
   * @var \Drupal\useraccesshub\SignIn
   */
  private $signIn;

  /**
   * The sessions.
   *
   * @var \Drupal\useraccesshub\Sessions
   */
  private $sessions;

  /**
   * The time.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  private $time;

  public function __construct(SignIn $signIn, Sessions $sessions, TimeInterface $time) {
    $this->signIn = $signIn;
    $this->sessions = $sessions;
    $this->time = $time;
  }

  /**
   * {@inheritdoc}
   *
   * @return static
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('useraccesshub.sign_in'),
      $container->get('useraccesshub.sessions'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Starts a sign-in: sends the browser to the hub.
   */
  public function start(Request $request): Response {
    if ($this->currentUser()->isAuthenticated()) {
      return $this->local($this->signIn->returnTo($request->query->get('return_to')), $request);
    }
    try {
      $start = $this->signIn->start($request);
    }
    catch (SignInRefused $e) {
      return $this->refused($e);
    }
    $response = new TrustedRedirectResponse($start['url']);
    $response->headers->setCookie($start['cookie']);
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * The hub posts the token here.
   */
  public function sso(Request $request): Response {
    try {
      $result = $this->signIn->finish($request);
    }
    catch (SignInRefused $e) {
      $response = $this->refused($e);
      $response->headers->setCookie($this->signIn->clearCookie());
      return $response;
    }
    if ($this->currentUser()->isAuthenticated() && (int) $this->currentUser()->id() !== (int) $result['account']->id()) {
      $this->sessions->logout();
    }
    $this->sessions->login($result['account']);
    // Mark the session as created by the hub, for the session guard. The
    // token's iat is on the hub's clock, for the emergency stop.
    $request->getSession()->set(SignIn::SESSION_KEY, [
      'sso' => $this->time->getCurrentTime(),
      'sub' => $result['sub'],
      'iat' => $result['iat'],
    ]);
    $this->getLogger('useraccesshub')->notice('Logged in @name (uid @uid) through User Access Hub.', [
      '@name' => $result['account']->getAccountName(),
      '@uid' => $result['account']->id(),
    ]);
    $response = $this->local($result['return_to'], $request);
    $response->headers->setCookie($this->signIn->clearCookie());
    return $response;
  }

  /**
   * Back to the login page with the reason.
   */
  private function refused(SignInRefused $e): RedirectResponse {
    $this->messenger()->addError($this->t("You weren't logged in. @reason", ['@reason' => $e->getMessage()]));
    $this->getLogger('useraccesshub')->notice('Login through User Access Hub refused (@reason).', ['@reason' => $e->reason]);
    return new RedirectResponse(Url::fromRoute('user.login')->toString());
  }

  /**
   * A redirect to a path on this site.
   */
  private function local(string $path, Request $request): RedirectResponse {
    return new RedirectResponse($request->getSchemeAndHttpHost() . $request->getBasePath() . $path);
  }

}
