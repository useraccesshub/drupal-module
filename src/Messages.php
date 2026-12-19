<?php

declare(strict_types=1);

namespace Drupal\useraccesshub;

/**
 * Messages for the person: core's messenger (Drupal 8.5), else the function.
 */
final class Messages {

  /**
   * Core's messenger, if any.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface|null
   */
  private $messenger;

  /**
   * Builds the service.
   *
   * @param \Drupal\Core\Messenger\MessengerInterface|null $messenger
   *   Core's messenger, from Drupal 8.5.
   */
  public function __construct($messenger = NULL) {
    $this->messenger = $messenger;
  }

  /**
   * Shows a status message.
   *
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message.
   */
  public function status($message) {
    $this->add($message, 'status');
  }

  /**
   * Shows a warning.
   *
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message.
   */
  public function warning($message) {
    $this->add($message, 'warning');
  }

  /**
   * Shows an error.
   *
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message.
   */
  public function error($message) {
    $this->add($message, 'error');
  }

  /**
   * Adds a message of a type.
   *
   * @param string|\Drupal\Component\Render\MarkupInterface $message
   *   The message.
   * @param string $type
   *   Status, warning or error.
   */
  private function add($message, string $type) {
    if ($this->messenger !== NULL) {
      $this->messenger->addMessage($message, $type);
      return;
    }
    // @phpstan-ignore function.deprecated (Drupal 8.0 to 8.4 have no messenger.)
    drupal_set_message($message, $type);
  }

}
