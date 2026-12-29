<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * A time the club has closed a thing, with the reason.
 *
 * A closure on a parent closes all of its children. Start and end follow the
 * same format and half-open rule as a booking of that thing.
 */
final readonly class Closure {

  public function __construct(
    public string $thing,
    public string $start,
    public string $end,
    public string $reason = '',
  ) {}

}
