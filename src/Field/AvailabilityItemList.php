<?php

declare(strict_types=1);

namespace Drupal\keyholder\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\node\NodeInterface;

/**
 * The times a thing is taken, waiting or closed, from now on.
 *
 * Computed on read, so members see availability through ordinary JSON:API
 * without any booking's owner, name or note. Bookings that touch are one.
 *
 * @extends \Drupal\Core\Field\FieldItemList<\Drupal\Core\Field\FieldItemInterface>
 */
final class AvailabilityItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $thing = $this->getEntity();
    if (!$thing instanceof NodeInterface || $thing->isNew()) {
      return;
    }
    foreach (\Drupal::service('keyholder.store')->availability($thing) as $delta => $slot) {
      $this->list[$delta] = $this->createItem($delta, $slot);
    }
  }

}
