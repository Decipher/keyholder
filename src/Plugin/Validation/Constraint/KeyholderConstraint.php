<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * Checks a booking against the booking rules, and how things are grouped.
 *
 * The violations sit on the entity, not on a field: JSON:API drops field
 * violations for fields a PATCH did not send.
 */
#[Constraint(
  id: 'Keyholder',
  label: new TranslatableMarkup('Keyholder', [], ['context' => 'Validation']),
  type: ['entity:node'],
)]
final class KeyholderConstraint extends SymfonyConstraint {

  /**
   * The message when another booking holds the lock.
   */
  public string $busy = 'Someone else is booking the same thing right now. Try again.';

  /**
   * The message when a thing is part of a part.
   */
  public string $nested = 'Something that is part of another thing cannot have parts of its own.';

}
