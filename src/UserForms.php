<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\useraccesshub\EventSubscriber\SessionGuard;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The login button and the linked-account form (sso-protocol.md §15).
 */
final class UserForms {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  private $connection;

  /**
   * The origins.
   *
   * @var \Drupal\useraccesshub\Origins
   */
  private $origins;

  /**
   * The accounts.
   *
   * @var \Drupal\useraccesshub\Accounts
   */
  private $accounts;

  /**
   * The managed roles.
   *
   * @var \Drupal\useraccesshub\ManagedRoles
   */
  private $managedRoles;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  private $requestStack;

  /**
   * The route match.
   *
   * @var \Drupal\Core\Routing\RouteMatchInterface
   */
  private $routeMatch;

  /**
   * The destination.
   *
   * @var \Drupal\Core\Routing\RedirectDestinationInterface
   */
  private $destination;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  private $dateFormatter;

  use StringTranslationTrait;

  /**
   * The mark, a hexagon, drawn in the button's amber.
   */
  private const MARK = '<svg viewBox="0 0 58 66" width="18" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" fill-rule="evenodd" d="M29 0 58 16.26v33.48L29 66 0 49.74V16.26ZM29 8.75 8 20.88v24.24l21 12.13 21-12.13V20.88Zm0 6.93 15 8.66v17.32L29 50.32l-15-8.66V24.34Zm0 9.24-7 4.04v8.08l7 4.04 7-4.04v-8.08Z"/></svg>';

  public function __construct(Connection $connection, Origins $origins, Accounts $accounts, ManagedRoles $managedRoles, RequestStack $requestStack, RouteMatchInterface $routeMatch, RedirectDestinationInterface $destination, DateFormatterInterface $dateFormatter, TranslationInterface $translation) {
    $this->connection = $connection;
    $this->origins = $origins;
    $this->accounts = $accounts;
    $this->managedRoles = $managedRoles;
    $this->requestStack = $requestStack;
    $this->routeMatch = $routeMatch;
    $this->destination = $destination;
    $this->dateFormatter = $dateFormatter;
    $this->setStringTranslation($translation);
  }

  /**
   * Adds Log in with User Access Hub to the login form (and so its block).
   *
   * A plain link, above the password form, shown only when the site and the
   * address it's reached at are connected.
   *
   * @param array<mixed> $form
   *   The user_login_form.
   */
  public function loginForm(array &$form): void {
    $cache = (new CacheableMetadata())
      ->addCacheTags(['config:useraccesshub.settings', Origins::CACHE_TAG])
      ->addCacheContexts(['url.site', 'url.path', 'url.query_args:destination', 'url.query_args:useraccesshub']);
    $request = $this->requestStack->getCurrentRequest();
    // Why the session guard logged someone out.
    $ended = $request !== NULL ? $request->query->get('useraccesshub') : NULL;
    $message = is_string($ended) ? SessionGuard::message($ended) : NULL;
    if ($message !== NULL) {
      $form['useraccesshub_ended'] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#weight' => -200,
        '#attributes' => ['class' => ['messages', 'messages--warning'], 'role' => 'alert'],
        '#value' => $message,
      ];
    }
    if ($request === NULL || !$this->connection->isConnected() || !$this->origins->isRegistered($request->getSchemeAndHttpHost())) {
      $cache->applyTo($form);
      return;
    }
    // Back to where the visitor was: the login page's destination, or the
    // page the login block is on.
    $query = [];
    $returnTo = $this->routeMatch->getRouteName() === 'user.login'
      ? $request->query->get('destination')
      : $this->destination->get();
    if (is_string($returnTo) && strncmp($returnTo, '/', strlen('/')) === 0 && strncmp($returnTo, '//', strlen('//')) !== 0) {
      $query['return_to'] = $returnTo;
    }
    $form['useraccesshub'] = [
      '#type' => 'container',
      '#weight' => -100,
      '#attributes' => ['class' => ['useraccesshub-login']],
      '#attached' => ['library' => ['useraccesshub/login']],
      'useraccesshub_button' => [
        '#type' => 'link',
        '#title' => Markup::create(self::MARK . '<span>' . $this->t('Log in with User Access Hub') . '</span>'),
        '#url' => Url::fromRoute('useraccesshub.sso_start', [], ['query' => $query]),
        '#attributes' => ['class' => ['useraccesshub-login__button']],
      ],
      'useraccesshub_or' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => ['class' => ['useraccesshub-login__or']],
        '#value' => $this->t('or log in with a password'),
      ],
    ];
    $cache->applyTo($form);
  }

  /**
   * The account form of a linked account: what the hub manages.
   *
   * Name and email are refreshed from the hub at each login, so they're
   * disabled; there's no password here, so the password fields go.
   *
   * @param array<mixed> $form
   *   The user_form.
   * @param \Drupal\user\UserInterface $account
   *   The account being edited.
   */
  public function accountForm(array &$form, UserInterface $account): void {
    $details = $account->isNew() ? NULL : $this->accounts->details((int) $account->id());
    if ($details === NULL) {
      return;
    }
    $form['useraccesshub_notice'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#weight' => -100,
      '#attributes' => ['class' => ['messages', 'messages--status'], 'role' => 'status'],
      'text' => [
        '#markup' => $this->t('<strong>This account logs in through User Access Hub.</strong> Name and email come from the hub at each login, and it has no password on this site.'),
      ],
    ];
    if ($details['blocked']) {
      $form['useraccesshub_notice']['blocked'] = [
        '#markup' => ' ' . $this->t('The hub removed its access, so it is blocked.'),
      ];
    }
    foreach (['name', 'mail'] as $field) {
      if (isset($form['account'][$field])) {
        $form['account'][$field]['#disabled'] = TRUE;
      }
    }
    foreach (['pass', 'current_pass'] as $field) {
      if (isset($form['account'][$field])) {
        $form['account'][$field]['#access'] = FALSE;
      }
    }
    if (isset($form['account']['roles']['#options']) && is_array($form['account']['roles']['#options'])) {
      $managed = $this->managedRoles->ids();
      foreach ($form['account']['roles']['#options'] as $id => $label) {
        if (in_array($id, $managed, TRUE)) {
          $form['account']['roles']['#options'][$id] = Markup::create(
            htmlspecialchars((string) $label) . ' <span class="useraccesshub-tag">' . $this->t('From the hub') . '</span>'
          );
        }
      }
      $form['account']['roles']['#description'] = $this->t('Roles marked <em>From the hub</em> are given in User Access Hub; changes to them here are replaced at the next login. Other roles are kept.');
    }
    $date = function (int $time): string {
      return $this->dateFormatter->format($time, 'long');
    };
    $lastLogin = (int) $account->getLastLoginTime();
    $form['useraccesshub'] = [
      '#type' => 'details',
      '#title' => $this->t('User Access Hub'),
      '#open' => TRUE,
      '#weight' => 90,
      'facts' => [
        '#type' => 'table',
        '#attributes' => ['class' => ['useraccesshub-facts']],
        '#rows' => [
          [
            ['data' => $this->t('Hub account'), 'header' => TRUE],
            ['data' => ['#markup' => '<code>' . htmlspecialchars($details['sub']) . '</code>']],
          ],
          [['data' => $this->t('Linked'), 'header' => TRUE], $date($details['linked'])],
          [['data' => $this->t('Last login'), 'header' => TRUE], $lastLogin > 0 ? $date($lastLogin) : $this->t('Never')],
        ],
      ],
      'remove' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['description']],
        '#value' => $this->t("To remove someone's access, remove it in the hub, which blocks the account here."),
      ],
      '#attached' => ['library' => ['useraccesshub/account']],
    ];
  }

}
