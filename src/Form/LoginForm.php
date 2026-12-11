<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * The Login tab: session length and where people go after logging in.
 */
final class LoginForm extends ConfigFormBase {

  /**
   * Longest login session choices, in seconds.
   */
  public const LIFETIMES = [3600, 14400, 28800, 43200, 86400, 259200, 604800];

  /**
   * After logging in, go to: a path on this site (as the config schema).
   */
  public const REDIRECT_PATTERN = '#^/(?![/\\\\])[^\\s]*$#';

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'useraccesshub_login';
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-return list<string>
   */
  protected function getEditableConfigNames(): array {
    return ['useraccesshub.settings'];
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $form
   * @phpstan-return array<string, mixed>
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['hub'] = ['#type' => 'details', '#title' => $this->t('Logging in through the hub'), '#open' => TRUE];
    $options = [];
    foreach (self::LIFETIMES as $seconds) {
      $label = $seconds < 86400
        ? $this->formatPlural(intdiv($seconds, 3600), '1 hour', '@count hours')
        : $this->formatPlural(intdiv($seconds, 86400), '1 day', '@count days');
      $options[$seconds] = $seconds === 43200 ? $this->t('@label (default)', ['@label' => $label]) : $label;
    }
    $form['hub']['session_lifetime'] = [
      '#type' => 'select',
      '#title' => $this->t('Longest login session'),
      '#options' => $options,
      '#default_value' => $this->config('useraccesshub.settings')->get('session_lifetime'),
      '#description' => $this->t("People are logged out after this and log in through the hub again. It's also the longest someone removed in the hub could stay logged in if the hub can't reach this site."),
    ];
    $form['hub']['redirect'] = [
      '#type' => 'textfield',
      '#title' => $this->t('After logging in, go to'),
      '#default_value' => $this->config('useraccesshub.settings')->get('redirect'),
      '#required' => TRUE,
      '#size' => 40,
      '#maxlength' => 255,
      '#description' => $this->t('A path on this site, starting with /. Used when someone logs in from the login page or from Open site in the hub; logging in from a particular page goes back to that page.'),
    ];

    $form['page'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t('The login page')],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('The login page and the login block show <em>Log in with User Access Hub</em> above the username and password form. Accounts linked to the hub can only log in through the hub; other accounts log in with their password as before. <a href=":login">See the login page</a>', [
          ':login' => Url::fromRoute('user.login')->toString(),
        ]),
      ],
      '#weight' => 100,
    ];
    $form['break_glass'] = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $this->t("If the hub can't be used")],
      'text' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t('An administrator with command-line access can create a one-time login link for any account:'),
      ],
      'command' => [
        '#type' => 'html_tag',
        '#tag' => 'pre',
        '#value' => 'drush uli --name=' . escapeshellarg($this->currentUser()->getAccountName()),
      ],
      'more' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t("Drupal's one-time links work once. The session lasts at most 1 hour for accounts linked to the hub, and is marked as break-glass in Recent log messages. It works even when the hub is down or the group is paused."),
      ],
      '#weight' => 101,
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * Drupal 10.0 and 10.1 have no #config_target, so the form checks what
   * the config schema's constraints say itself.
   *
   * @phpstan-param array<mixed> $form
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!in_array((int) $form_state->getValue('session_lifetime'), self::LIFETIMES, TRUE)) {
      $form_state->setErrorByName('session_lifetime', $this->t('Choose one of the session lengths listed.'));
    }
    if (!preg_match(self::REDIRECT_PATTERN, (string) $form_state->getValue('redirect'))) {
      $form_state->setErrorByName('redirect', $this->t('A path on this site, starting with a single /, like /user.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('useraccesshub.settings')
      ->set('session_lifetime', (int) $form_state->getValue('session_lifetime'))
      ->set('redirect', trim((string) $form_state->getValue('redirect')))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
