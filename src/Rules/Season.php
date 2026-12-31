<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * A part of every year when some things have different rules.
 *
 * It runs from $start to the day before $end, each year, as "MM-DD". It may
 * run past new year, such as "12-20" to "02-01". A booking falls in the
 * season its start date falls in.
 */
final readonly class Season {

  /**
   * Creates a season.
   *
   * @param string $id
   *   An id for the season.
   * @param string $label
   *   Its name, such as "Peak season".
   * @param string[] $things
   *   The things it applies to. A thing's parts are included.
   * @param string $start
   *   The first day, "MM-DD".
   * @param string $end
   *   The day after the last, "MM-DD".
   * @param array<string, mixed> $rules
   *   The rules it replaces, by the names a Thing uses, such as
   *   ['arrivalDays' => [7], 'quotaMax' => 7].
   * @param string[] $rotation
   *   Members who take turns at it, in order. Empty for no turns.
   * @param int $rotationFrom
   *   The year the first member in $rotation has the turn.
   * @param string|null $openBefore
   *   How long before the season starts it opens to everyone, as an ISO 8601
   *   period such as P2M. NULL keeps it for the turn until it starts.
   */
  public function __construct(
    public string $id,
    public string $label,
    public array $things,
    public string $start,
    public string $end,
    public array $rules,
    public array $rotation = [],
    public int $rotationFrom = 0,
    public ?string $openBefore = NULL,
  ) {}

  /**
   * Whether a date, "YYYY-MM-DD", is in the season.
   */
  public function covers(string $date): bool {
    $day = substr($date, 5, 5);
    return $this->start < $this->end
      ? $day >= $this->start && $day < $this->end
      : $day >= $this->start || $day < $this->end;
  }

  /**
   * The first day of the season a date is in, "YYYY-MM-DD".
   */
  public function startOf(string $date): string {
    $year = (int) substr($date, 0, 4);
    if ($this->start >= $this->end && substr($date, 5, 5) < $this->end) {
      $year--;
    }
    return sprintf('%04d-%s', $year, $this->start);
  }

  /**
   * Whose turn it is in the season starting on a date, if it has turns.
   */
  public function turn(string $season_start): ?string {
    $count = count($this->rotation);
    if ($count === 0) {
      return NULL;
    }
    $years = (int) substr($season_start, 0, 4) - $this->rotationFrom;
    // Years before the first turn count back from the end of the list.
    return $this->rotation[(($years % $count) + $count) % $count];
  }

  /**
   * The day the season starting on a date opens to everyone.
   */
  public function opensOn(string $season_start): string {
    return $this->openBefore === NULL ? $season_start : Time::subtractPeriod($season_start, $this->openBefore);
  }

}
