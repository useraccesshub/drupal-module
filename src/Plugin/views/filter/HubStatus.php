<?php

declare(strict_types=1);

namespace Drupal\useraccesshub\Plugin\views\filter;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Condition;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\views\Plugin\views\filter\InOperator;
use Drupal\useraccesshub\Accounts;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Filters users by their link to User Access Hub: linked, blocked, neither.
 *
 * Added to the People list at runtime (useraccesshub_views_pre_view), so a
 * site's customised view isn't altered.
 *
 * @ViewsFilter("useraccesshub_status")
 */
final class HubStatus extends InOperator {

  /**
   * The database the links are in.
   *
   * @var \Drupal\Core\Database\Connection
   */
  private $database;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin's configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin's definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $filter = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $filter->database = $container->get('database');
    return $filter;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The statuses.
   */
  public function getValueOptions(): array {
    $this->valueOptions = [
      'linked' => $this->t('Linked'),
      'blocked' => $this->t('Blocked by the hub'),
      'not_linked' => $this->t('Not linked'),
    ];
    return $this->valueOptions;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, array<string, mixed>>
   *   Only "is one of".
   */
  public function operators() {
    return array_intersect_key(parent::operators(), ['in' => TRUE]);
  }

  /**
   * {@inheritdoc}
   */
  public function query() {
    $values = array_intersect(array_map('strval', (array) $this->value), array_keys($this->getValueOptions()));
    if ($values === []) {
      return;
    }
    $this->ensureMyTable();
    /** @var \Drupal\views\Plugin\views\query\Sql $query */
    $query = $this->query;
    $field = "$this->tableAlias.uid";
    // The database service, as Sql::getConnection() (from Drupal 9.1) gives.
    $database = $this->database;
    // Connection::condition() arrived in Drupal 8.9.
    $or = method_exists($database, 'condition') ? $database->condition('OR') : new Condition('OR');
    // Per status: blocked by the hub (or NULL for any link), and whether
    // the account is or isn't among those links.
    $conditions = ['linked' => [FALSE, 'IN'], 'blocked' => [TRUE, 'IN'], 'not_linked' => [NULL, 'NOT IN']];
    foreach ($values as $value) {
      list($blocked, $operator) = $conditions[$value];
      $or->condition($field, $this->links($database, $blocked), $operator);
    }
    // Sql::addWhere() takes a condition object, as core's search filter
    // passes, though its docblock says string.
    // @phpstan-ignore argument.type
    $query->addWhere($this->options['group'], $or);
  }

  /**
   * The linked uids: blocked by the hub, not, or all.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database.
   * @param bool|null $blocked
   *   Whether blocked by the hub; NULL for every link.
   *
   * @return \Drupal\Core\Database\Query\SelectInterface
   *   The query for the uids.
   */
  private function links(Connection $database, $blocked): SelectInterface {
    $alias = 'useraccesshub_' . ($blocked === NULL ? 'all' : ($blocked ? 'blocked' : 'linked'));
    $select = $database->select(Accounts::TABLE, $alias)->fields($alias, ['uid']);
    if ($blocked !== NULL) {
      $select->condition('blocked', (int) $blocked);
    }
    return $select;
  }

}
