<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;

/**
 * One thing a guest does when they arrive or leave.
 */
#[FieldType(
  id: 'keyholder_step',
  label: new TranslatableMarkup('Step'),
  description: new TranslatableMarkup('Something a guest does when they arrive or leave.'),
  default_widget: 'keyholder_step',
  no_ui: TRUE,
)]
final class StepItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'text' => DataDefinition::create('string')->setLabel(new TranslatableMarkup('What to do'))->setRequired(TRUE)->addConstraint('Length', ['max' => 255]),
      'important' => DataDefinition::create('boolean')->setLabel(new TranslatableMarkup('Remind the guest if they leave without doing it')),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'text' => ['type' => 'varchar', 'length' => 255],
        'important' => ['type' => 'int', 'size' => 'tiny'],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): string {
    return 'text';
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty(): bool {
    return trim((string) $this->get('text')->getValue()) === '';
  }

}
