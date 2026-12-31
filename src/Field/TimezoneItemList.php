<?php

declare(strict_types=1);

namespace Drupal\keyholder\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * The time zone a thing's dates are in, such as "Australia/Melbourne".
 *
 * @extends \Drupal\Core\Field\FieldItemList<\Drupal\Core\Field\FieldItemInterface>
 */
final class TimezoneItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $this->list[0] = $this->createItem(0, \Drupal::service('keyholder.store')->timezone());
  }

}
