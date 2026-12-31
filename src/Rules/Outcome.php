<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * What a transition did, or why it did nothing.
 *
 * The caller saves the booking and the declined ones in one transaction,
 * then sends the mails after it commits.
 */
final readonly class Outcome {

  /**
   * Creates an outcome.
   *
   * @param Booking $booking
   *   The booking as it should be saved. Unchanged when it failed.
   * @param Violation[] $violations
   *   Why it failed. Empty when it worked.
   * @param Booking[] $declined
   *   Other requests declined as a result, to save with it.
   * @param array<int, array{to: string, template: string, booking: Booking}> $mails
   *   Mails to send after saving. 'to' is 'member' or 'approvers'.
   */
  public function __construct(
    public Booking $booking,
    public array $violations = [],
    public array $declined = [],
    public array $mails = [],
  ) {}

  /**
   * Whether the transition happened.
   */
  public function ok(): bool {
    return !$this->violations;
  }

}
