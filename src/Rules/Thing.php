<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * Something members can book, with its rules.
 *
 * A rule left NULL is taken from the parent thing, then from the defaults.
 * Lodge rooms use this: the lodge holds the rules, each room its beds.
 */
final readonly class Thing {

  /**
   * Creates a thing.
   *
   * @param string $id
   *   A stable id, such as the node UUID.
   * @param string $label
   *   The name members see.
   * @param string|null $unit
   *   One of 'hour', 'day' or 'night'.
   * @param string|null $parent
   *   The id of the thing this one belongs to, such as a room's lodge.
   * @param int|null $sleeps
   *   The most people this thing takes.
   * @param int|null $minLength
   *   The shortest booking, in units.
   * @param int|null $maxLength
   *   The longest booking, in units.
   * @param string|null $ahead
   *   How far ahead a booking may start, as an ISO 8601 period: P14D, P6M.
   * @param int|null $leadDays
   *   How many days ahead a booking must start. 0 means today is fine.
   * @param array<int, array{string, string}|array<int, array{string, string}>>|null $openHours
   *   For hour things: ISO weekday (1 is Monday) => [open, close], "HH:MM".
   *   A day with a break has a list of them.
   * @param int[]|null $arrivalDays
   *   For day and night things: the ISO weekdays a booking may start on.
   * @param int[]|null $departureDays
   *   The ISO weekdays a stay may end on, or the last day of a hire.
   * @param int|null $lengthStep
   *   Bookings come in blocks of this many units, such as 7 for whole weeks.
   * @param string|null $startTime
   *   When a day or night booking starts on its first day: arrive or collect.
   * @param string|null $endTime
   *   When it ends on its last day: leave or return.
   * @param bool|null $needsApproval
   *   Whether an approver must accept each request.
   * @param bool|null $allowSelfApproval
   *   Whether an approver may accept their own request.
   * @param int|null $quotaMax
   *   The most one member may book in a period.
   * @param string|null $quotaUnit
   *   What the limit counts: 'units' (hours, days or nights) or 'bookings'.
   * @param string|null $quotaPeriod
   *   The period the limit is for: 'season', 'year', 'month' or 'week'.
   * @param string[] $approvers
   *   The user ids who accept or decline requests.
   * @param bool $bookable
   *   FALSE for a thing that is only booked through its children.
   */
  public function __construct(
    public string $id,
    public string $label,
    public ?string $unit = NULL,
    public ?string $parent = NULL,
    public ?int $sleeps = NULL,
    public ?int $minLength = NULL,
    public ?int $maxLength = NULL,
    public ?string $ahead = NULL,
    public ?int $leadDays = NULL,
    public ?array $openHours = NULL,
    public ?array $arrivalDays = NULL,
    public ?array $departureDays = NULL,
    public ?int $lengthStep = NULL,
    public ?string $startTime = NULL,
    public ?string $endTime = NULL,
    public ?bool $needsApproval = NULL,
    public ?bool $allowSelfApproval = NULL,
    public ?int $quotaMax = NULL,
    public ?string $quotaUnit = NULL,
    public ?string $quotaPeriod = NULL,
    public array $approvers = [],
    public bool $bookable = TRUE,
  ) {}

}
