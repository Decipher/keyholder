<?php

declare(strict_types=1);

namespace Drupal\keyholder\Hook;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\keyholder\Field\StepItemList;
use Drupal\keyholder\Steps;

/**
 * Adds the steps to bookings, and sends the reminders.
 */
final readonly class StepHooks {

  public function __construct(
    private Steps $steps,
  ) {}

  /**
   * Adds the steps to do to a booking.
   */
  #[Hook('entity_bundle_field_info')]
  public function entityBundleFieldInfo(EntityTypeInterface $entity_type, string $bundle): array {
    if ($entity_type->id() !== 'node' || $bundle !== 'keyholder_booking') {
      return [];
    }
    return [
      'steps' => BaseFieldDefinition::create('keyholder_booking_step')
        ->setName('steps')
        ->setTargetEntityTypeId('node')
        ->setTargetBundle('keyholder_booking')
        ->setLabel(new TranslatableMarkup('Steps'))
        ->setDescription(new TranslatableMarkup('What to do on arrival and before leaving.'))
        ->setComputed(TRUE)
        ->setReadOnly(TRUE)
        ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
        ->setClass(StepItemList::class),
    ];
  }

  /**
   * Reminds guests who left something undone.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->steps->remind();
  }

}
