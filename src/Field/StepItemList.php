<?php

declare(strict_types=1);

namespace Drupal\keyholder\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\keyholder\Steps;
use Drupal\node\NodeInterface;

/**
 * What to do on arrival and before leaving, for one booking.
 *
 * @extends \Drupal\Core\Field\FieldItemList<\Drupal\Core\Field\FieldItemInterface>
 */
final class StepItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $booking = $this->getEntity();
    if (!$booking instanceof NodeInterface) {
      return;
    }
    foreach (array_values(\Drupal::service(Steps::class)->forBooking($booking)) as $delta => $step) {
      $this->list[$delta] = $this->createItem($delta, $step);
    }
  }

}
