<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * A booking or a request for one.
 *
 * Start and end are club-local strings, never converted to another timezone.
 * Hour things use "YYYY-MM-DDTHH:MM", day and night things "YYYY-MM-DD".
 * The range is half-open: [start, end). A night booking ends on the day the
 * guests leave, and a day booking on the day after the last day.
 */
final readonly class Booking {

  public const string WAITING = 'waiting';
  public const string CONFIRMED = 'confirmed';
  public const string DECLINED = 'declined';
  public const string CANCELLED = 'cancelled';

  /**
   * Creates a booking.
   *
   * @param string|null $id
   *   NULL for a request that is not saved yet.
   * @param string[] $things
   *   The thing ids. Several only for rooms of one parent.
   * @param string $start
   *   The first moment, club-local.
   * @param string $end
   *   The moment after the last, club-local.
   * @param string $member
   *   The user id of the member it is for.
   * @param int $people
   *   How many people.
   * @param string $state
   *   One of the class constants.
   * @param string $note
   *   The member's note.
   * @param string|null $askedAt
   *   When it was asked for, club-local "YYYY-MM-DDTHH:MM".
   * @param string|null $decidedBy
   *   The user id who accepted, declined or cancelled it.
   * @param string|null $decidedAt
   *   When that happened.
   * @param string|null $reason
   *   Why it was declined or cancelled, shown to the member.
   */
  public function __construct(
    public ?string $id,
    public array $things,
    public string $start,
    public string $end,
    public string $member,
    public int $people = 1,
    public string $state = self::WAITING,
    public string $note = '',
    public ?string $askedAt = NULL,
    public ?string $decidedBy = NULL,
    public ?string $decidedAt = NULL,
    public ?string $reason = NULL,
  ) {}

  /**
   * Whether it keeps its dates from everyone else.
   */
  public function holds(): bool {
    return $this->state === self::CONFIRMED;
  }

  /**
   * Whether it still counts: not declined or cancelled.
   */
  public function isLive(): bool {
    return in_array($this->state, [self::WAITING, self::CONFIRMED], TRUE);
  }

  /**
   * Returns a copy with some values changed.
   */
  public function with(array $values): self {
    return new self(...array_merge(get_object_vars($this), $values));
  }

}
