<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * A step a guest has done.
 *
 * A client sends only the key of the step. The rest is filled in on save.
 */
#[FieldType(
  id: 'keyholder_tick',
  label: new TranslatableMarkup('Ticked step'),
  description: new TranslatableMarkup('A step a guest has done.'),
  no_ui: TRUE,
)]
final class TickItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'step' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('The key of the step'))->setRequired(TRUE)->addConstraint('Length', ['max' => 16]),
      'text' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('What the step said then')),
      'by' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('Who ticked it')),
      'at' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('When they ticked it')),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'step' => ['type' => 'varchar', 'length' => 16],
        'text' => ['type' => 'varchar', 'length' => 255],
        'by' => ['type' => 'varchar', 'length' => 128],
        'at' => ['type' => 'varchar', 'length' => 16],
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
