<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Field\FieldWidget;

use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A line of text for a step, and whether it is important.
 */
#[FieldWidget(
  id: 'keyholder_step',
  label: new TranslatableMarkup('Step'),
  field_types: ['keyholder_step'],
)]
final class StepWidget extends WidgetBase {

  /**
   * {@inheritdoc}
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The steps.
   * @param int $delta
   *   Which step this is.
   * @param array<string, mixed> $element
   *   The element to add to.
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form's state.
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    $item = $items->get($delta);
    $element['text'] = [
      '#type' => 'textfield',
      '#title' => $this->t('What to do'),
      '#default_value' => $item?->get('text')->getValue() ?? '',
      '#maxlength' => 255,
    ];
    $element['important'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Important'),
      '#default_value' => (bool) $item?->get('important')->getValue(),
    ];
    return $element;
  }

}
