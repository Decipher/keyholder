<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * A member's share of one season at a place.
 *
 * Only used by the computed history field, so it never has storage.
 */
#[FieldType(
  id: 'keyholder_history',
  label: new TranslatableMarkup('Booking history'),
  description: new TranslatableMarkup("A member's share of one season."),
  no_ui: TRUE,
)]
final class BookingHistoryItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'season' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Season')),
      'from' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('The day that season started')),
      'units' => DataDefinition::create('integer')->setLabel(new TranslatableMarkup('Hours, days or nights booked')),
      'bookings' => DataDefinition::create('integer')->setLabel(new TranslatableMarkup('Bookings')),
      'turn' => DataDefinition::create('boolean')->setLabel(new TranslatableMarkup('Whether it was their turn')),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'season' => ['type' => 'varchar', 'length' => 255],
        'from' => ['type' => 'varchar', 'length' => 10],
        'units' => ['type' => 'int'],
        'bookings' => ['type' => 'int'],
        'turn' => ['type' => 'int', 'size' => 'tiny'],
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
    return $this->get('from')->getValue() === NULL;
  }

}
