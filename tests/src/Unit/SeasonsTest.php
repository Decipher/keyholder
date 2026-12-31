<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Unit;

use Drupal\keyholder\Rules\Booking;
use Drupal\keyholder\Rules\Context;
use Drupal\keyholder\Rules\Outcome;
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
 * Tests seasons, member limits, changeover days, blocks and turns.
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
   * When waiting requests do not count, the limit is checked on acceptance.
   */
  public function testLimitWhenAccepting(): void {
    $first = $this->booking('wombat', '2027-03-07', '2027-03-14', Booking::CONFIRMED);
    $second = $this->booking('wagtail', '2027-03-21', '2027-03-28', Booking::WAITING);
    $accept = fn (Context $context): Outcome => Rules::transition($second, 'accept', 'admin', TRUE, $context, Q::NOW);

    $violations = $accept($this->easter(['quotaCountsWaiting' => FALSE], [$first]))->violations;
    $this->assertCount(1, $violations);
    $this->assertSame('over_quota', $violations[0]->code);
    $this->assertSame('This member already has 7 of up to 7 nights each Easter, so it can only be declined.', $violations[0]->text());

    // Another waiting request uses up nothing yet.
    $this->assertSame([], $accept($this->easter(['quotaCountsWaiting' => FALSE], [$first->with(['state' => Booking::WAITING])]))->violations);
    // Otherwise it was checked when they asked, so a new limit is not used.
    $this->assertSame([], $accept($this->easter([], [$first]))->violations);
  }

  /**
   * Where seasons overlap, a booking counts in the first one only.
   */
  public function testOverlappingSeasons(): void {
    $rules = ['quotaMax' => 1, 'quotaUnit' => 'bookings'];
    $early = new Season('early', 'Early', ['lodge'], '03-01', '04-01', $rules);
    $later = new Season('later', 'Later', ['lodge'], '03-15', '05-01', $rules);
    $march = $this->booking('wombat', '2027-03-20', '2027-03-22', Booking::CONFIRMED);
    $context = $this->context([], ['seasons' => [$early, $later]], [$march]);
    $this->assertSame([], $this->codes($this->booking('wagtail', '2027-04-05', '2027-04-07'), $context));
    $this->assertSame(['quota'], $this->codes($this->booking('wagtail', '2027-03-28', '2027-03-30'), $context));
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
   * The sample's own seasons agree with its bookings.
   */
  public function testSampleSeasons(): void {
    $context = $this->context([], ['seasons' => Q::seasons()]);
    $history = Rules::history('neil', $context->things['wombat'], $context, Q::NOW, 1);
    $expected = [
      'season' => 'Christmas at the lodge',
      'from' => '2026-12-20',
      'units' => 7,
      'bookings' => 1,
      'turn' => TRUE,
    ];
    $this->assertSame($expected, $history[0]);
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
   * Christmas at the lodge, with turns that started with Rosa in 2026.
   */
  private function christmas(?string $open_before = NULL): Season {
    return new Season('xmas', 'Christmas', ['lodge'], '12-20', '01-05', [], ['rosa', Q::ME, 'callum'], 2026, $open_before);
  }

  /**
   * The turn moves on one member each year, in both directions.
   */
  public function testTurnMovesOn(): void {
    $season = $this->christmas();
    $turns = array_map(fn (int $year): ?string => $season->turn($year . '-12-20'), range(2024, 2029));
    $this->assertSame([Q::ME, 'callum', 'rosa', Q::ME, 'callum', 'rosa'], $turns);
    $this->assertNull((new Season('x', 'X', [], '01-01', '02-01', []))->turn('2027-01-01'));
  }

  /**
   * Only the member whose turn it is may book until the season opens.
   */
  public function testNotYourTurn(): void {
    // Christmas 2027 is Imogen's. It opens to all on 20 October.
    $context = $this->context([], ['seasons' => [$this->christmas('P2M')]]);
    $rosa = $this->booking('wombat', '2027-12-22', '2027-12-26')->with(['member' => 'rosa']);
    $violations = Rules::validate($rosa, $context, '2027-10-19T09:00');
    $this->assertCount(1, $violations);
    $this->assertSame('not_your_turn', $violations[0]->code);
    $this->assertSame("Christmas is someone else's turn until 2027-10-20.", $violations[0]->text());
    $this->assertNotContains(Q::ME, $violations[0]->params);

    $this->assertSame([], Rules::validate($rosa->with(['member' => Q::ME]), $context, '2027-10-19T09:00'));
    $this->assertSame([], Rules::validate($rosa, $context, '2027-10-20T09:00'));
    // January belongs to the season that started in December.
    $january = $rosa->with(['start' => '2028-01-02', 'end' => '2028-01-04']);
    $this->assertSame('not_your_turn', Rules::validate($january, $context, '2027-10-19T09:00')[0]->code);

    // Without an opening time, it is kept until the season starts.
    $context = $this->context([], ['seasons' => [$this->christmas()]]);
    $this->assertSame('not_your_turn', Rules::validate($rosa, $context, '2027-12-19T09:00')[0]->code);
    $this->assertSame([], Rules::validate($rosa->with(['start' => '2027-12-23']), $context, '2027-12-20T09:00'));
  }

  /**
   * A stay cannot run into someone else's turn by starting before it.
   */
  public function testStayRunsIntoTurn(): void {
    $context = $this->context(['lodge' => ['ahead' => 'P2Y']], ['seasons' => [$this->christmas()]]);
    $rosa = $this->booking('wombat', '2027-12-18', '2027-12-22')->with(['member' => 'rosa']);
    $codes = fn (Booking $b): array => $this->codes($b, $context);
    $this->assertSame(['not_your_turn'], $codes($rosa));
    $this->assertSame([], $codes($rosa->with(['member' => Q::ME])));
    // They leave on the day it starts, or arrive on the day it ends.
    $this->assertSame([], $codes($rosa->with(['end' => '2027-12-20'])));
    $this->assertSame([], $codes($rosa->with(['start' => '2028-01-05', 'end' => '2028-01-08'])));
    // Theirs this year, and somebody else's at the end of the same stay.
    $long = $this->context(['lodge' => ['ahead' => 'P2Y', 'maxLength' => 400]], ['seasons' => [$this->christmas()]]);
    $this->assertSame(['not_your_turn'], $this->codes($this->booking('wombat', '2027-12-20', '2028-12-22'), $long));
    $this->assertSame([], $this->codes($this->booking('wombat', '2027-12-20', '2028-12-20'), $long));
    // Christmas 2028 is Callum's, and this stay is longer than the rules allow.
    $this->assertSame(['too_long', 'not_your_turn'], $codes($this->booking('wombat', '2028-01-05', '9999-01-05')));
  }

  /**
   * History counts a member's confirmed bookings of the place, by season.
   */
  public function testHistory(): void {
    $rosa = fn (string $thing, string $start, string $end, string $state): Booking => $this->booking($thing, $start, $end, $state)->with(['member' => 'rosa']);
    $context = $this->context([], ['seasons' => [$this->christmas()]], [
      $rosa('wombat', '2026-12-21', '2026-12-28', Booking::CONFIRMED),
      $rosa('wagtail', '2027-01-02', '2027-01-03', Booking::CONFIRMED),
      $rosa('bogong', '2025-12-22', '2025-12-24', Booking::CONFIRMED),
      // None of these count.
      $rosa('bogong', '2025-12-26', '2025-12-27', Booking::CANCELLED),
      $rosa('cabin', '2025-12-26', '2025-12-27', Booking::CONFIRMED),
      $this->booking('possum', '2025-12-26', '2025-12-27', Booking::CONFIRMED),
    ]);
    $expected = [
      ['season' => 'Christmas', 'from' => '2026-12-20', 'units' => 8, 'bookings' => 2, 'turn' => TRUE],
      ['season' => 'Christmas', 'from' => '2025-12-20', 'units' => 2, 'bookings' => 1, 'turn' => FALSE],
      ['season' => 'Christmas', 'from' => '2024-12-20', 'units' => 0, 'bookings' => 0, 'turn' => FALSE],
    ];
    $history = fn (string $now): array => Rules::history('rosa', $context->things['possum'], $context, $now, 3);
    $this->assertSame($expected, $history('2027-08-01T09:00'));
    // A season joins the list on its first day.
    $this->assertSame('2026-12-20', $history('2027-12-19T09:00')[0]['from']);
    $this->assertSame('2027-12-20', $history('2027-12-20T09:00')[0]['from']);
    // The cabin has no season, so it has no history.
    $this->assertSame([], Rules::history('rosa', $context->things['cabin'], $context, Q::NOW));
  }

  /**
   * Where seasons overlap, history shows a booking in the first one only.
   */
  public function testHistoryOfOverlappingSeasons(): void {
    $early = new Season('early', 'Early', ['lodge'], '03-01', '04-01', []);
    $later = new Season('later', 'Later', ['lodge'], '03-15', '05-01', []);
    $march = $this->booking('wombat', '2027-03-20', '2027-03-22', Booking::CONFIRMED);
    $context = $this->context([], ['seasons' => [$early, $later]], [$march]);
    $history = Rules::history(Q::ME, $context->things['wombat'], $context, '2027-08-01T09:00', 1);
    $this->assertSame(['Later' => 0, 'Early' => 1], array_column($history, 'bookings', 'season'));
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
    // A stay that is only partly in the season needs it too, on either side.
    $this->assertSame(Booking::WAITING, $state($this->booking('wagtail', '2027-04-29', '2027-05-02')));
    $this->assertSame(Booking::WAITING, $state($this->booking('wagtail', '2027-07-30', '2027-08-02')));
    $this->assertSame(Booking::CONFIRMED, $state($this->booking('wagtail', '2027-07-30', '2027-08-01')));
  }

  /**
   * A season for one room counts, whichever room is picked first.
   */
  public function testSeasonOfTheSecondRoom(): void {
    $season = new Season('wagtail', 'Wagtail week', ['wagtail'], '03-01', '05-01', ['quotaMax' => 1], ['rosa'], 2027, 'P1D');
    $context = $this->context(['lodge' => ['ahead' => 'P1Y']], ['seasons' => [$season]]);
    foreach ([['wagtail', 'echidna'], ['echidna', 'wagtail']] as $rooms) {
      $request = new Booking(NULL, $rooms, '2027-03-08', '2027-03-10', Q::ME, 2);
      $this->assertSame(['quota', 'not_your_turn'], $this->codes($request, $context));
    }
  }

}
