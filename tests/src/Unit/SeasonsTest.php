<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Unit;

use Drupal\keyholder\Rules\Booking;
use Drupal\keyholder\Rules\Context;
use Drupal\keyholder\Rules\Rules;
use Drupal\keyholder\Rules\Season;
use Drupal\keyholder\Rules\Settings;
use Drupal\keyholder\Rules\Thing;
use Drupal\keyholder\Rules\Violation;
use Drupal\Tests\keyholder\Fixtures\Quillbrook as Q;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests seasons, member limits, changeover days and blocks.
 */
#[Group('keyholder')]
final class SeasonsTest extends TestCase {

  /**
   * The sample, with some things' rules changed and extra bookings.
   *
   * @param array<string, array<string, mixed>> $changes
   *   Rule values by thing id.
   * @param array<string, mixed> $settings
   *   Named arguments for the settings.
   * @param \Drupal\keyholder\Rules\Booking[] $extra
   *   Bookings to add.
   */
  private function context(array $changes = [], array $settings = [], array $extra = []): Context {
    $change = fn (Thing $t): Thing => new Thing(...array_merge(get_object_vars($t), $changes[$t->id] ?? []));
    return new Context(
      array_map($change, Q::thingList()),
      array_merge(Q::bookings(), $extra),
      Q::closures(),
      new Settings(...$settings),
    );
  }

  /**
   * Easter at the lodge: Sunday to Sunday, whole weeks, one week a member.
   *
   * @param array<string, mixed> $settings
   *   Named arguments for the settings.
   * @param \Drupal\keyholder\Rules\Booking[] $extra
   *   Bookings to add.
   */
  private function easter(array $settings = [], array $extra = []): Context {
    $season = new Season('easter', 'Easter', ['lodge'], '03-01', '05-01', [
      'arrivalDays' => [7],
      'departureDays' => [7],
      'minLength' => 7,
      'lengthStep' => 7,
      'maxLength' => 14,
      'quotaMax' => 7,
    ]);
    return $this->context([], ['seasons' => [$season]] + $settings, $extra);
  }

  /**
   * A booking of the member's, or a request when it has no state.
   */
  private function booking(string $thing, string $start, string $end, ?string $state = NULL): Booking {
    return new Booking($state === NULL ? NULL : 'x' . $start, [$thing], $start, $end, Q::ME, 2, $state ?? Booking::WAITING);
  }

  /**
   * The codes of the rules a request breaks.
   */
  private function codes(Booking $request, Context $context): array {
    return array_map(fn (Violation $v): string => $v->code, Rules::validate($request, $context, Q::NOW));
  }

  /**
   * A season on the lodge applies to its rooms, and only within its dates.
   *
   * @param string $start
   *   When the stay starts.
   * @param string $end
   *   When it ends.
   * @param string[] $codes
   *   The rules it breaks.
   */
  #[DataProvider('dataProviderEasterStays')]
  public function testEasterStays(string $start, string $end, array $codes): void {
    $this->assertSame($codes, $this->codes($this->booking('wagtail', $start, $end), $this->easter()));
  }

  /**
   * Stays at the lodge. 7 March 2027 is a Sunday.
   */
  public static function dataProviderEasterStays(): \Iterator {
    yield 'Sunday to Sunday' => ['2027-03-07', '2027-03-14', []];
    yield 'Saturday to Saturday' => ['2027-03-06', '2027-03-13', ['arrival_day', 'departure_day']];
    yield 'ten nights' => ['2027-03-07', '2027-03-17', ['length_step', 'departure_day', 'quota']];
    yield 'two nights' => ['2027-03-07', '2027-03-09', ['too_short', 'departure_day']];
    yield 'before the season' => ['2027-02-16', '2027-02-18', []];
    yield 'starting on its last Sunday' => ['2027-04-25', '2027-05-02', []];
    yield 'the day it ends' => ['2027-05-01', '2027-05-03', []];
  }

  /**
   * A hire by the day ends on its last day, not the day after.
   */
  public function testLastDayOfHire(): void {
    $context = $this->context(['trailer' => ['departureDays' => [5], 'needsApproval' => FALSE]]);
    // Thursday 18 and Friday 19 February.
    $two_days = $this->booking('trailer', '2027-02-18', '2027-02-20')->with(['people' => 1]);
    $this->assertSame([], $this->codes($two_days, $context));
    $this->assertSame(['departure_day'], $this->codes($two_days->with(['end' => '2027-02-19']), $context));
  }

  /**
   * One week each: a second one is refused, and says why.
   */
  public function testOneWeekEachSeason(): void {
    $first = $this->booking('wombat', '2027-03-07', '2027-03-14', Booking::CONFIRMED);
    $second = $this->booking('wagtail', '2027-03-21', '2027-03-28');
    $context = $this->easter([], [$first]);
    $violations = Rules::validate($second, $context, Q::NOW);
    $this->assertCount(1, $violations);
    $this->assertSame('Up to 7 nights each Easter. You already have 7.', $violations[0]->text());

    // Someone else has their own week, and next year starts afresh.
    $this->assertSame([], $this->codes($second->with(['member' => 'rosa']), $context));
    $this->assertNotContains('quota', $this->codes($this->booking('wagtail', '2028-03-05', '2028-03-12'), $context));
  }

  /**
   * Moving a booking does not count it twice.
   */
  public function testChangeDoesNotCountItself(): void {
    $first = $this->booking('wombat', '2027-03-07', '2027-03-14', Booking::CONFIRMED);
    $moved = $first->with(['start' => '2027-03-14', 'end' => '2027-03-21']);
    $this->assertSame([], $this->codes($moved, $this->easter([], [$first])));
  }

  /**
   * Which of the member's other bookings use up the limit.
   *
   * @param string $state
   *   The state of the other booking.
   * @param bool $counts_waiting
   *   The setting for waiting requests.
   * @param string[] $codes
   *   The rules the second request breaks.
   */
  #[DataProvider('dataProviderWhatCounts')]
  public function testWhatCounts(string $state, bool $counts_waiting, array $codes): void {
    $first = $this->booking('wombat', '2027-03-07', '2027-03-14', $state);
    $second = $this->booking('wagtail', '2027-03-21', '2027-03-28');
    $this->assertSame($codes, $this->codes($second, $this->easter(['quotaCountsWaiting' => $counts_waiting], [$first])));
  }

  /**
   * States for testWhatCounts().
   */
  public static function dataProviderWhatCounts(): \Iterator {
    yield 'confirmed' => [Booking::CONFIRMED, FALSE, ['quota']];
    yield 'waiting' => [Booking::WAITING, TRUE, ['quota']];
    yield 'waiting, when it does not count' => [Booking::WAITING, FALSE, []];
    yield 'declined' => [Booking::DECLINED, TRUE, []];
    yield 'cancelled' => [Booking::CANCELLED, TRUE, []];
  }

  /**
   * A limit works without a season, for each period.
   *
   * @param string $period
   *   The period of the limit.
   * @param string $within
   *   A day in the same period as Friday 12 February 2027.
   * @param string $after
   *   A day in the next one.
   */
  #[DataProvider('dataProviderPeriods')]
  public function testPeriods(string $period, string $within, string $after): void {
    $court = new Thing(
      'court',
      'Court',
      'hour',
      sleeps: 4,
      ahead: 'P2Y',
      openHours: array_fill(1, 7, ['07:00', '21:00']),
      quotaMax: 1,
      quotaUnit: 'bookings',
      quotaPeriod: $period,
    );
    // The sample's own court bookings would count too, so leave them out.
    $context = new Context([$court], [$this->booking('court', '2027-02-12T09:00', '2027-02-12T10:00', Booking::CONFIRMED)]);
    $this->assertSame(['quota'], $this->codes($this->booking('court', $within . 'T13:00', $within . 'T15:00'), $context));
    $this->assertSame([], $this->codes($this->booking('court', $after . 'T13:00', $after . 'T15:00'), $context));
  }

  /**
   * Periods for testPeriods().
   */
  public static function dataProviderPeriods(): \Iterator {
    yield 'week' => ['week', '2027-02-14', '2027-02-15'];
    yield 'month' => ['month', '2027-02-28', '2027-03-01'];
    yield 'year' => ['year', '2027-12-31', '2028-01-01'];
    yield 'season, when there is none' => ['season', '2027-12-31', '2028-01-01'];
  }

  /**
   * The week over new year is one week.
   */
  public function testWeekOverNewYear(): void {
    $court = new Thing('court', 'Court', 'day', ahead: 'P2Y', quotaMax: 1, quotaPeriod: 'week');
    // Friday 31 December 2027, then Saturday 1 and Monday 3 January.
    $friday = $this->booking('court', '2027-12-31', '2028-01-01', Booking::CONFIRMED)->with(['people' => 1]);
    $context = new Context([$court], [$friday]);
    $saturday = $friday->with(['id' => NULL, 'start' => '2028-01-01', 'end' => '2028-01-02']);
    $this->assertSame(['quota'], $this->codes($saturday, $context));
    $this->assertSame([], $this->codes($saturday->with(['start' => '2028-01-03', 'end' => '2028-01-04']), $context));
  }

  /**
   * A season can run past new year, and counts as one.
   */
  public function testSeasonPastNewYear(): void {
    $summer = new Season('summer', 'Summer', ['lodge'], '12-20', '02-01', ['quotaMax' => 7]);
    $this->assertTrue($summer->covers('2026-12-25'));
    $this->assertTrue($summer->covers('2027-01-31'));
    $this->assertFalse($summer->covers('2027-02-01'));
    $this->assertSame('2026-12-20', $summer->startOf('2027-01-10'));
    $this->assertSame('2027-12-20', $summer->startOf('2027-12-24'));

    $december = $this->booking('wombat', '2027-12-26', '2028-01-02', Booking::CONFIRMED);
    $context = $this->context(['lodge' => ['ahead' => 'P2Y']], ['seasons' => [$summer]], [$december]);
    $this->assertSame(['quota'], $this->codes($this->booking('wagtail', '2028-01-10', '2028-01-12'), $context));
  }

  /**
   * A season can change whether an approver has to say yes.
   */
  public function testSeasonApproval(): void {
    $quiet = new Season('quiet', 'Quiet', ['lodge'], '05-01', '08-01', ['needsApproval' => FALSE]);
    $context = $this->context([], ['seasons' => [$quiet]]);
    $state = fn (Booking $b): string => Rules::transition($b, 'submit', Q::ME, FALSE, $context, Q::NOW)->booking->state;
    $this->assertSame(Booking::CONFIRMED, $state($this->booking('wagtail', '2027-05-10', '2027-05-12')));
    $this->assertSame(Booking::WAITING, $state($this->booking('wagtail', '2027-04-10', '2027-04-12')));
  }

}
