<?php

declare(strict_types=1);

namespace Drupal\keyholder\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\node\NodeInterface;

/**
 * The booking member's past share of each season at the place.
 *
 * Only approvers of the booking's things can see it.
 *
 * @extends \Drupal\Core\Field\FieldItemList<\Drupal\Core\Field\FieldItemInterface>
 */
final class HistoryItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $booking = $this->getEntity();
    if (!$booking instanceof NodeInterface || $booking->get('keyholder_things')->isEmpty()) {
      return;
    }
    foreach (\Drupal::service('keyholder.store')->history($booking) as $delta => $row) {
      $this->list[$delta] = $this->createItem($delta, $row);
    }
  }

}
