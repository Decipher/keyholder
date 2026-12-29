<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * One time a thing is not free: taken, waiting or closed.
 *
 * Only used by the computed availability field, so it never has storage.
 * It has no property for who booked.
 */
#[FieldType(
  id: 'keyholder_slot',
  label: new TranslatableMarkup('Booking slot'),
  description: new TranslatableMarkup('A time a thing is taken, waiting or closed.'),
  no_ui: TRUE,
)]
final class BookingSlotItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'start' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Start'))->setRequired(TRUE),
      'end' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('End'))->setRequired(TRUE),
      'status' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Status: taken, waiting or closed')),
      'part' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('The part it is for, such as a room')),
      'reason' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Why it is closed')),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'start' => ['type' => 'varchar', 'length' => 16],
        'end' => ['type' => 'varchar', 'length' => 16],
        'status' => ['type' => 'varchar', 'length' => 16],
        'part' => ['type' => 'varchar', 'length' => 64],
        'reason' => ['type' => 'varchar', 'length' => 255],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty(): bool {
    return $this->get('start')->getValue() === NULL;
  }

}
