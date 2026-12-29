<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * A step for one booking.
 *
 * Only used by the computed steps field, so it never has storage.
 */
#[FieldType(
  id: 'keyholder_booking_step',
  label: new TranslatableMarkup('Booking step'),
  description: new TranslatableMarkup('A step for one booking.'),
  no_ui: TRUE,
)]
final class BookingStepItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'step' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('The key to tick it off with')),
      'stage' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Stage: arrival or departure')),
      'thing' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('The thing it belongs to')),
      'text' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('What to do')),
      'important' => DataDefinition::create('boolean')->setLabel(new TranslatableMarkup('Whether the guest is reminded')),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'step' => ['type' => 'varchar', 'length' => 16],
        'stage' => ['type' => 'varchar', 'length' => 16],
        'thing' => ['type' => 'varchar', 'length' => 128],
        'text' => ['type' => 'varchar', 'length' => 255],
        'important' => ['type' => 'int', 'size' => 'tiny'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): string {
    return 'step';
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty(): bool {
    return trim((string) $this->get('step')->getValue()) === '';
  }

}
