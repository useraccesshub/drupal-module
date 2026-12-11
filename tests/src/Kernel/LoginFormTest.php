<?php

declare(strict_types=1);

namespace Drupal\Tests\useraccesshub\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\useraccesshub\Form\LoginForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Login tab.
 *
 * @group useraccesshub
 */
#[CoversClass(LoginForm::class)]
#[Group('useraccesshub')]
#[RunTestsInSeparateProcesses]
final class LoginFormTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'useraccesshub'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'useraccesshub']);
    $this->container->get('router.builder')->rebuild();
    $this->setCurrentUser($this->createUser(['administer user access hub'], 'robin'));
  }

  /**
   * Defaults: 12 hours, /user.
   */
  public function testDefaults(): void {
    $config = $this->config('useraccesshub.settings');
    $this->assertSame(43200, $config->get('session_lifetime'));
    $this->assertSame('/user', $config->get('redirect'));
    $form = $this->container->get('form_builder')->getForm(LoginForm::class);
    $this->assertSame(43200, $form['hub']['session_lifetime']['#default_value']);
    $this->assertCount(7, $form['hub']['session_lifetime']['#options']);
    $this->assertSame('12 hours (default)', (string) $form['hub']['session_lifetime']['#options'][43200]);
    $this->assertSame('7 days', (string) $form['hub']['session_lifetime']['#options'][604800]);
    $this->assertSame("drush uli --name='robin'", $form['break_glass']['command']['#value']);
  }

  /**
   * Saving valid values.
   */
  public function testSave(): void {
    $errors = $this->submit(['session_lifetime' => '86400', 'redirect' => '/node/1?welcome=1']);
    $this->assertSame([], $errors);
    $this->assertSame(86400, $this->config('useraccesshub.settings')->get('session_lifetime'));
    $this->assertSame('/node/1?welcome=1', $this->config('useraccesshub.settings')->get('redirect'));
  }

  /**
   * Only paths on this site; only the listed lifetimes.
   */
  public function testInvalid(): void {
    $paths = [
      'https://evil.example.com',
      '//evil.example.com',
      '/\\evil.example.com',
      'user',
      '/user page',
      'javascript:alert(1)',
    ];
    foreach ($paths as $bad) {
      $errors = $this->submit(['session_lifetime' => '43200', 'redirect' => $bad]);
      $this->assertArrayHasKey('redirect', $errors, $bad);
    }
    $errors = $this->submit(['session_lifetime' => '999', 'redirect' => '/user']);
    $this->assertArrayHasKey('session_lifetime', $errors);
    $this->assertSame('/user', $this->config('useraccesshub.settings')->get('redirect'));
  }

  /**
   * Submits the form.
   *
   * @param array<string, string> $values
   *   The values.
   *
   * @return array<string, mixed>
   *   The errors.
   */
  private function submit(array $values): array {
    $form_state = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm(LoginForm::class, $form_state);
    return $form_state->getErrors();
  }

}
