<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\useraccesshub\Connection;
use Drupal\useraccesshub\Disconnect;
use Drupal\useraccesshub\Messages;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Disconnect, asking what happens to the linked accounts (§15).
 *
 * See mockups/spoke/drupal-disconnect.html. The same question is added to
 * the module's uninstall confirmation (useraccesshub.module).
 */
final class DisconnectForm extends ConfirmFormBase {

  /**
   * The connection.
   *
   * @var \Drupal\useraccesshub\Connection
   */
  protected $connection;

  /**
   * Messages for the person.
   *
   * @var \Drupal\useraccesshub\Messages
   */
  protected $messages;

  /**
   * The disconnect.
   *
   * @var \Drupal\useraccesshub\Disconnect
   */
  protected $disconnect;

  public function __construct(Connection $connection, Disconnect $disconnect, Messages $messages) {
    $this->messages = $messages;
    $this->connection = $connection;
    $this->disconnect = $disconnect;
  }

  /**
   * {@inheritdoc}
   *
   * @return static
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('useraccesshub.connection'),
      $container->get('useraccesshub.disconnect'),
      $container->get('useraccesshub.messages')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'useraccesshub_disconnect';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Disconnect @site from User Access Hub?', ['@site' => $this->config('system.site')->get('name')]);
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('useraccesshub.settings');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Disconnect');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Logins through the hub stop working here.');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    if ($this->connection->siteId() === NULL) {
      $form['not_connected'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t("This site isn't connected to User Access Hub."),
      ];
      $form['back'] = ['#type' => 'link', '#title' => $this->t('Back to Connection'), '#url' => $this->getCancelUrl()];
      return $form;
    }
    $form = self::question($form, $this->disconnect->linked());
    $form['after'] = [
      '#theme' => 'item_list',
      '#items' => [
        $this->t('The site ID is removed, so nobody can log in through the hub here.'),
        $this->t('Managed roles and login settings are kept in case you connect again.'),
        $this->t('The hub notices at its next check and shows the site as disconnected. To stop paying for it, a group owner removes it in User Access Hub.'),
      ],
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $delete = $this->disconnect->disconnect((string) ($form_state->getValue('useraccesshub_accounts') ?? 'keep'));
    $this->disconnect->queueDelete($delete);
    $this->messages->status($this->t('Disconnected from User Access Hub.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * The question: what happens to the linked accounts.
   *
   * @param array<string, mixed> $form
   *   The form to add it to.
   * @param array{active: array<int, string>, blocked: array<int, string>, spared: array<int, string>} $linked
   *   From Disconnect::linked().
   *
   * @return array<string, mixed>
   *   The form.
   */
  public static function question(array $form, array $linked): array {
    $count = count($linked['active']);
    if ($count === 0 && $linked['blocked'] === []) {
      $form['useraccesshub_accounts'] = ['#type' => 'value', '#value' => 'keep'];
      return $form;
    }
    $form['useraccesshub_accounts'] = [
      '#type' => 'radios',
      '#title' => new TranslatableMarkup('What should happen to the @count accounts linked to the hub?', ['@count' => $count]),
      '#default_value' => 'keep',
      '#options' => [
        'keep' => new TranslatableMarkup('Keep them as normal accounts'),
        'block' => new TranslatableMarkup('Block them'),
        'delete' => new TranslatableMarkup('Delete them'),
      ],
      'keep' => ['#description' => new TranslatableMarkup('They keep their roles and content. Their passwords are random, so each person uses <em>Reset your password</em> on the login page to set one.')],
      'block' => ['#description' => new TranslatableMarkup("They can't log in until an administrator unblocks them in People. Their content stays as it is.")],
      'delete' => ['#description' => new TranslatableMarkup("Their content is kept and attributed to Anonymous, as with Drupal's own <em>Delete the account and make its content belong to the Anonymous user</em>.")],
    ];
    if ($count > 0) {
      $form['useraccesshub_list'] = [
        '#type' => 'details',
        '#title' => new TranslatableMarkup('Show the @count accounts', ['@count' => $count]),
        'names' => ['#plain_text' => implode(', ', $linked['active'])],
      ];
    }
    $notes = [];
    if ($linked['blocked'] !== []) {
      $notes[] = new TranslatableMarkup('@names, which the hub blocked, stays blocked. It is deleted if you choose <em>Delete them</em>.', ['@names' => implode(', ', $linked['blocked'])]);
    }
    if ($linked['spared'] !== []) {
      $notes[] = new TranslatableMarkup("@names (your own account, or the site's first account) is kept as a normal account whatever you choose.", ['@names' => implode(', ', $linked['spared'])]);
    }
    if ($notes !== []) {
      $form['useraccesshub_notes'] = ['#theme' => 'item_list', '#items' => $notes];
    }
    return $form;
  }

}
