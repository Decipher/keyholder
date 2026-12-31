<?php

declare(strict_types=1);

namespace Drupal\keyholder\Plugin\Validation\Constraint;

use Drupal\keyholder\BookingStore;
use Drupal\keyholder\Steps;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates a booking node with the booking rules.
 *
 * It takes the lock first and keeps it until the request ends, so the save
 * that follows sees the same bookings this check saw.
 */
final class KeyholderConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly BookingStore $store,
    private readonly Steps $steps,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new self($container->get('keyholder.store'), $container->get('keyholder.steps'), $container->get('current_user'));
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $entity, Constraint $constraint): void {
    // Syncing saves, such as default content, are not judged by the clock.
    // Presave skips them too, and no web client can set the flag.
    if (!$constraint instanceof KeyholderConstraint || !$entity instanceof NodeInterface || $entity->isSyncing()) {
      return;
    }
    if ($entity->bundle() === 'keyholder_thing' && $this->store->nestsTooDeep($entity)) {
      $this->context->buildViolation($constraint->nested)->atPath('keyholder_part_of')->setCode('nested')->addViolation();
    }
    if ($entity->bundle() === 'keyholder_closure') {
      [$start, $end] = [(string) $entity->get('keyholder_start')->value, (string) $entity->get('keyholder_end')->value];
      // A day without a time starts at midnight.
      $moment = fn (string $text): string => strlen($text) === 10 ? $text . 'T00:00' : substr($text, 0, 16);
      if ($start !== '' && $end !== '' && $moment($end) <= $moment($start)) {
        $this->context->buildViolation($constraint->backwards)->setCode('end_before_start')->addViolation();
      }
    }
    if ($entity->bundle() !== 'keyholder_booking') {
      return;
    }
    if (!$this->store->lock($entity)) {
      $this->context->buildViolation($constraint->busy)->setCode('busy')->addViolation();
      return;
    }
    $outcome = $this->steps->evaluate($entity, $this->currentUser) ?? $this->store->evaluate($entity, $this->currentUser);
    foreach ($outcome->violations as $violation) {
      $this->context->buildViolation($violation->message, $violation->params)
        ->setCode($violation->code)
        ->addViolation();
    }
  }

}
