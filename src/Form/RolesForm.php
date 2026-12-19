<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The Managed roles tab: the only roles the hub can give (§8, §15).
 */
final class RolesForm extends ConfigFormBase {

  /**
   * The managed roles.
   *
   * @var \Drupal\useraccesshub\ManagedRoles
   */
  protected $managedRoles;

  /**
   * The date formatter.
   *
   * @var \Drupal\Core\Datetime\DateFormatterInterface
   */
  protected $dateFormatter;

  /**
   * {@inheritdoc}
   *
   * ConfigFormBase's constructor gained an argument in Drupal 10.2, so the
   * parent builds the form and the services are set after.
   *
   * @return static
   */
  public static function create(ContainerInterface $container) {
    $form = parent::create($container);
    $form->managedRoles = $container->get('useraccesshub.managed_roles');
    $form->dateFormatter = $container->get('date.formatter');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'useraccesshub_roles';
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
    $form['lock'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => $this->t("The hub can only give the roles ticked here, and only this site can change the list. Someone who takes over a hub account still can't give themselves a role that isn't ticked."),
    ];

    $options = [];
    foreach ($this->managedRoles->available() as $id => $label) {
      $options[$id] = $this->t('@label <code>@id</code>', ['@label' => $label, '@id' => $id]);
    }
    $read = $this->managedRoles->lastRead();
    $form['roles'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Roles the hub may give'),
      '#options' => $options,
      '#default_value' => $this->config('useraccesshub.settings')->get('roles'),
      '#field_prefix' => '<p>' . $this->t('Check what each role can do on <a href=":permissions">Permissions</a> before ticking it. Anyone given a role that can administer users, roles or permissions can change this list and give themselves more.', [
        ':permissions' => Url::fromRoute('user.admin_permissions')->toString(),
      ]) . '</p>',
      '#description' => $this->t("Authenticated user and Anonymous user can't be managed. Changes apply here straight away. The hub reads this list once a day, or when someone clicks Read roles now in the hub (@read). People who already have a role you untick keep it; the hub just stops giving it.", [
        '@read' => $read === NULL
          ? $this->t('not read yet')
          : $this->t('last read @time', ['@time' => $this->dateFormatter->format($read, 'medium')]),
      ]),
    ];
    if ($options === []) {
      $form['roles']['#description'] = $this->t('This site has no roles the hub could give yet. <a href=":roles">Add a role</a> first.', [
        ':roles' => Url::fromRoute('entity.user_role.collection')->toString(),
      ]);
    }
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   *
   * Drupal 10.0 and 10.1 have no #config_target, so the form saves itself.
   *
   * @phpstan-param array<mixed> $form
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $roles = $form_state->getValue('roles');
    $this->config('useraccesshub.settings')
      ->set('roles', self::toConfig(is_array($roles) ? $roles : []))
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * The ticked checkboxes as a plain list of role IDs, for config.
   *
   * @param array<string, string|int> $value
   *   The checkboxes' value: role ID => role ID, or 0 when unticked.
   *
   * @return list<string>
   *   The ticked role IDs.
   */
  public static function toConfig(array $value): array {
    return array_values(array_filter($value, 'is_string'));
  }

}
