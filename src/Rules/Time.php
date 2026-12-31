<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * Club-local date and time strings, with no timezone anywhere.
 *
 * All arithmetic runs in UTC on purpose: the strings are wall-clock values,
 * and UTC has no daylight saving jumps to shift them.
 */
final class Time {

  private const string DATE = '/^\d{4}-\d{2}-\d{2}$/';
  private const string MOMENT = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/';

  /**
   * Whether a value is in the format a thing of this unit uses.
   */
  public static function valid(string $value, string $unit): bool {
    $pattern = $unit === 'hour' ? self::MOMENT : self::DATE;
    if (!preg_match($pattern, $value)) {
      return FALSE;
    }
    $format = $unit === 'hour' ? '!Y-m-d\TH:i' : '!Y-m-d';
    $parsed = \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'));
    return $parsed && $parsed->format(substr($format, 1)) === $value;
  }

  /**
   * Whether [a, b) and [c, d) share any moment.
   *
   * Values of one format compare correctly as strings.
   */
  public static function overlaps(string $a, string $b, string $c, string $d): bool {
    return $a < $d && $c < $b;
  }

  /**
   * Joins stretches that overlap, or where one starts as another ends.
   *
   * @param list<array{string, string}> $stretches
   *   A start and an end each.
   *
   * @return list<array{string, string}>
   *   As few stretches as cover the same time, in order.
   */
  public static function join(array $stretches): array {
    sort($stretches);
    $joined = [];
    foreach ($stretches as [$start, $end]) {
      $last = count($joined) - 1;
      if ($last >= 0 && $start <= $joined[$last][1]) {
        $joined[$last] = [$joined[$last][0], max($joined[$last][1], $end)];
      }
      else {
        $joined[] = [$start, $end];
      }
    }
    return $joined;
  }

  /**
   * Parses a date or moment.
   */
  public static function parse(string $value): \DateTimeImmutable {
    $utc = new \DateTimeZone('UTC');
    return strlen($value) === 10
      ? new \DateTimeImmutable($value . 'T00:00', $utc)
      : new \DateTimeImmutable($value, $utc);
  }

  /**
   * The length of [start, end) in units: hours, or days and nights.
   *
   * Returns NULL for an hour booking that is not a whole number of hours.
   */
  public static function length(string $start, string $end, string $unit): ?int {
    $seconds = self::parse($end)->getTimestamp() - self::parse($start)->getTimestamp();
    $size = $unit === 'hour' ? 3600 : 86400;
    return $seconds % $size === 0 ? intdiv($seconds, $size) : NULL;
  }

  /**
   * The date part of a value.
   */
  public static function date(string $value): string {
    return substr($value, 0, 10);
  }

  /**
   * The time part of a moment.
   */
  public static function clock(string $value): string {
    return substr($value, 11, 5);
  }

  /**
   * The ISO weekday of a value: 1 is Monday, 7 is Sunday.
   */
  public static function weekday(string $value): int {
    return (int) self::parse($value)->format('N');
  }

  /**
   * A date plus a number of days.
   */
  public static function addDays(string $date, int $days): string {
    return self::parse($date)->modify(sprintf('%+d days', $days))->format('Y-m-d');
  }

  /**
   * Every date a booking uses, up to a limit.
   *
   * The day a stay or hire ends is not one, as the next one can start then.
   *
   * @param string $start
   *   The first moment or date.
   * @param string $end
   *   The moment or date after the last.
   * @param int $limit
   *   The most dates. A year of them meets every season.
   *
   * @return \Generator<string>
   *   Dates, "YYYY-MM-DD".
   */
  public static function dates(string $start, string $end, int $limit = 366): \Generator {
    $date = self::date($start);
    for ($i = 0; $i === 0 || $i < $limit && $date < self::date($end); $i++) {
      yield $date;
      $date = self::addDays($date, 1);
    }
  }

  /**
   * A date plus an ISO 8601 period, such as P14D or P6M.
   */
  public static function addPeriod(string $date, string $period): string {
    return self::parse($date)->add(new \DateInterval($period))->format('Y-m-d');
  }

  /**
   * A date less an ISO 8601 period, such as P2M.
   */
  public static function subtractPeriod(string $date, string $period): string {
    return self::parse($date)->sub(new \DateInterval($period))->format('Y-m-d');
  }

  /**
   * The moment a booking starts: its start, or its first day at a set time.
   */
  public static function startMoment(string $start, string $unit, string $start_time): string {
    return $unit === 'hour' ? $start : $start . 'T' . $start_time;
  }

}
