<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Unit;

use Drupal\keyholder\Rules\Violation;
use Drupal\keyholder\Rules\Booking;
use Drupal\keyholder\Rules\Context;
use Drupal\keyholder\Rules\Outcome;
use Drupal\keyholder\Rules\Rules;
use Drupal\keyholder\Rules\Settings;
use Drupal\keyholder\Rules\Thing;
use Drupal\keyholder\Rules\Time;
use Drupal\Tests\keyholder\Fixtures\Quillbrook as Q;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Tests the booking rules against the Quillbrook sample.
 */
final class RulesTest extends TestCase {

  /**
   * The sample, with optional settings.
   */
  private function context(?Settings $settings = NULL, array $extra = []): Context {
    return new Context(Q::thingList(), array_merge(Q::bookings(), $extra), Q::closures(), $settings ?? new Settings());
  }

  /**
   * The codes of the rules a request breaks.
   */
  private function codes(Booking $request, ?Context $context = NULL, string $now = Q::NOW): array {
    return array_map(fn (Violation $v): string => $v->code, Rules::validate($request, $context ?? $this->context(), $now));
  }

  /**
   * A request by Imogen.
   */
  private function ask(array $things, string $start, string $end, int $people = 1, string $member = Q::ME): Booking {
    return new Booking(NULL, $things, $start, $end, $member, $people);
  }

  /**
   * The sample club is consistent: nothing confirmed overlaps.
   */
  public function testSampleConfirmedAndClosedNeverOverlap(): void {
    $context = $this->context();
    $confirmed = array_filter($context->bookings, fn (Booking $b): bool => $b->state === Booking::CONFIRMED);
    foreach ($confirmed as $a) {
      foreach ($confirmed as $b) {
        if ($a->id < $b->id) {
          $this->assertFalse($context->clash($a, $b), "$a->id clashes with $b->id");
        }
      }
      foreach ($context->closures as $closure) {
        $ids = array_merge(...array_map(fn (string $id): array => $context->lineage($context->things[$id]), $a->things));
        $this->assertFalse(in_array($closure->thing, $ids, TRUE) && Time::overlaps($a->start, $a->end, $closure->start, $closure->end), "$a->id meets a closure");
      }
    }
  }

  /**
   * The sample bookings are as long as their things allow.
   */
  public function testSampleBookingsKeepTheirOwnLimits(): void {
    $context = $this->context();
    foreach ($context->bookings as $booking) {
      $thing = $context->things[$booking->things[0]];
      $unit = $context->rule($thing, 'unit');
      $length = Time::length($booking->start, $booking->end, $unit);
      $this->assertGreaterThanOrEqual($context->rule($thing, 'minLength'), $length, $booking->id);
      $this->assertLessThanOrEqual($context->rule($thing, 'maxLength'), $length, $booking->id);
    }
  }

  /**
   * Worked lodge example is free and sleeps seven.
   */
  public function testWorkedLodgeExampleIsFreeAndSleepsSeven(): void {
    $context = $this->context();
    $request = $this->ask(['wagtail', 'echidna', 'lyrebird'], Q::day(16), Q::day(19), 7);
    $this->assertSame([], $this->codes($request, $context));
    $sleeps = array_sum(array_map(fn (string $id): mixed => $context->rule($context->things[$id], 'sleeps'), $request->things));
    $this->assertSame(7, $sleeps);
    $this->assertSame(['too_many_people'], $this->codes($request->with(['people' => 8]), $context));
  }

  /**
   * Court booked at once.
   */
  public function testCourtBookedAtOnce(): void {
    $request = $this->ask(['court'], Q::at(13, 13), Q::at(13, 15), 4);
    $outcome = Rules::transition($request, 'submit', Q::ME, FALSE, $this->context(), Q::NOW);
    $this->assertTrue($outcome->ok());
    $this->assertSame(Booking::CONFIRMED, $outcome->booking->state);
    $this->assertSame('member', $outcome->mails[0]['to']);
  }

  /**
   * Cabin waits for approval.
   */
  public function testCabinWaitsForApproval(): void {
    $request = $this->ask(['cabin'], Q::day(25), Q::day(28), 4);
    $outcome = Rules::transition($request, 'submit', Q::ME, FALSE, $this->context(), Q::NOW);
    $this->assertTrue($outcome->ok(), implode(' ', array_map(fn (Violation $v): string => $v->text(), $outcome->violations)));
    $this->assertSame(Booking::WAITING, $outcome->booking->state);
    $this->assertSame(['to' => 'approvers', 'template' => 'requested'], array_slice($outcome->mails[0], 0, 2));
  }

  /**
   * Each request breaks the one rule named.
   */
  #[DataProvider('dataProviderBrokenRule')]
  public function testBrokenRule(array $things, string $start, string $end, int $people, string $code): void {
    $this->assertSame([$code], array_values(array_unique($this->codes($this->ask($things, $start, $end, $people)))));
  }

  /**
   * Requests and the one rule each breaks.
   */
  public static function dataProviderBrokenRule(): array {
    return [
      'court three hours' => [['court'], Q::at(13, 12), Q::at(13, 15), 2, 'too_long'],
      'court half hour' => [['court'], '2027-02-13T12:00', '2027-02-13T12:30', 2, 'not_whole_hours'],
      'court before opening' => [['court'], Q::at(13, 6), Q::at(13, 7), 2, 'outside_hours'],
      'court after closing' => [['court'], Q::at(13, 20), Q::at(13, 22), 2, 'outside_hours'],
      'court five people' => [['court'], Q::at(13, 13), Q::at(13, 14), 5, 'too_many_people'],
      'court three weeks ahead' => [['court'], '2027-03-02T10:00', '2027-03-02T11:00', 2, 'too_far_ahead'],
      'court earlier today' => [['court'], Q::at(9, 8), Q::at(9, 9), 2, 'past'],
      'court taken' => [['court'], Q::at(13, 9), Q::at(13, 11), 2, 'taken'],
      'court closed' => [['court'], Q::at(11, 9), Q::at(11, 10), 2, 'closed'],
      'cabin one night' => [['cabin'], Q::day(15), Q::day(16), 2, 'too_short'],
      'cabin eight nights' => [['cabin'], '2027-03-01', '2027-03-09', 2, 'too_long'],
      'cabin roof' => [['cabin'], Q::day(24), Q::day(27), 2, 'closed'],
      'cabin taken' => [['cabin'], Q::day(11), Q::day(13), 2, 'taken'],
      'trailer tyres' => [['trailer'], Q::day(12), Q::day(13), 1, 'closed'],
      'trailer three days' => [['trailer'], Q::day(16), Q::day(19), 1, 'too_long'],
      'room broken window' => [['quoll'], Q::day(16), Q::day(18), 2, 'closed'],
      'whole lodge as one thing' => [['lodge'], Q::day(25), Q::day(27), 10, 'not_bookable'],
      'room and cabin together' => [['wombat', 'cabin'], '2027-03-01', '2027-03-03', 2, 'mixed_things'],
      'end before start' => [['cabin'], Q::day(18), Q::day(16), 2, 'end_before_start'],
      'bad date' => [['cabin'], '2027-02-30', '2027-03-02', 2, 'bad_format'],
      'hour format on a night thing' => [['cabin'], '2027-03-01T14:00', '2027-03-03T10:00', 2, 'bad_format'],
      'unknown thing' => [['boat'], Q::day(16), Q::day(18), 2, 'unknown_thing'],
    ];
  }

  /**
   * Back to back nights do not clash.
   */
  public function testBackToBackNightsDoNotClash(): void {
    // Tobias leaves the cabin on the 12th and Leilani arrives the same day.
    $this->assertSame([], $this->codes($this->ask(['cabin'], Q::day(16), Q::day(18), 2), $this->context()));
    $leaving = $this->ask(['cabin'], Q::day(26), '2027-03-01', 2, 'rosa');
    $arriving = $this->ask(['cabin'], '2027-03-01', '2027-03-03', 2);
    $this->assertFalse($this->context()->clash($leaving, $arriving));
  }

  /**
   * Back to back hours do not clash.
   */
  public function testBackToBackHoursDoNotClash(): void {
    // The court is taken 8 to 10 and 10 to noon on the 13th; noon to 2 is free.
    $this->assertSame([], $this->codes($this->ask(['court'], Q::at(13, 12), Q::at(13, 14), 2)));
  }

  /**
   * Waiting requests do not hold dates.
   */
  public function testWaitingRequestsDoNotHoldDates(): void {
    // Marek and Jonas both wait for nights from the 19th; Imogen may ask too.
    $request = $this->ask(['cabin'], Q::day(20), Q::day(22), 2);
    $this->assertSame([], $this->codes($request));
    $this->assertCount(2, Rules::competing($request, $this->context()));
  }

  /**
   * Waiting requests hold dates when set.
   */
  public function testWaitingRequestsHoldDatesWhenSet(): void {
    $request = $this->ask(['cabin'], Q::day(20), Q::day(22), 2);
    $this->assertSame(['held'], $this->codes($request, $this->context(new Settings(waitingHoldsDates: TRUE))));
  }

  /**
   * Own waiting request blocks second one.
   */
  public function testOwnWaitingRequestBlocksSecondOne(): void {
    // Imogen already waits for the hall on the 20th, 2 to 6 pm.
    $this->assertSame(['own_waiting'], $this->codes($this->ask(['hall'], Q::at(20, 15), Q::at(20, 17), 10)));
  }

  /**
   * Accept declines the clashing request.
   */
  public function testAcceptDeclinesTheClashingRequest(): void {
    $context = $this->context();
    $marek = $this->find($context, 'marek', ['cabin']);
    $outcome = Rules::transition($marek, 'accept', Q::APPROVER, FALSE, $context, Q::NOW);
    $this->assertTrue($outcome->ok());
    $this->assertSame(Booking::CONFIRMED, $outcome->booking->state);
    $this->assertSame(Q::APPROVER, $outcome->booking->decidedBy);
    $this->assertCount(1, $outcome->declined);
    $this->assertSame('jonas', $outcome->declined[0]->member);
    $this->assertSame(Booking::DECLINED, $outcome->declined[0]->state);
    $this->assertSame(['member', 'member'], array_column($outcome->mails, 'to'));
  }

  /**
   * Accept leaves clashes when set and they are then overtaken.
   */
  public function testAcceptLeavesClashesWhenSetAndTheyAreThenOvertaken(): void {
    $settings = new Settings(onAccept: Settings::ON_ACCEPT_LEAVE);
    $context = $this->context($settings);
    $marek = $this->find($context, 'marek', ['cabin']);
    $outcome = Rules::transition($marek, 'accept', Q::APPROVER, FALSE, $context, Q::NOW);
    $this->assertSame([], $outcome->declined);

    // With Marek confirmed, Jonas's request can only be declined.
    $after = new Context(Q::thingList(), $this->replace($context->bookings, $outcome->booking), Q::closures(), $settings);
    $jonas = $this->find($after, 'jonas', ['cabin']);
    $codes = array_map(fn (Violation $v): string => $v->code, Rules::transition($jonas, 'accept', Q::APPROVER, FALSE, $after, Q::NOW)->violations);
    $this->assertSame(['overtaken'], $codes);
    $this->assertTrue(Rules::transition($jonas, 'decline', Q::APPROVER, FALSE, $after, Q::NOW, 'Someone else has these nights.')->ok());
  }

  /**
   * Two approvals of clashing requests only one wins.
   */
  public function testTwoApprovalsOfClashingRequestsOnlyOneWins(): void {
    // The second approval re-reads storage under the lock and sees the first.
    $context = $this->context(new Settings(onAccept: Settings::ON_ACCEPT_LEAVE));
    $first = Rules::transition($this->find($context, 'marek', ['cabin']), 'accept', Q::APPROVER, FALSE, $context, Q::NOW);
    $after = new Context(Q::thingList(), $this->replace($context->bookings, $first->booking), Q::closures(), $context->settings);
    $second = Rules::transition($this->find($after, 'jonas', ['cabin']), 'accept', Q::APPROVER, FALSE, $after, Q::NOW);
    $this->assertTrue($first->ok());
    $this->assertFalse($second->ok());
  }

  /**
   * Losing double approval has its own code.
   */
  public function testLosingDoubleApprovalHasItsOwnCode(): void {
    // With decline_clashes, the second approver finds the request declined.
    $context = $this->context();
    $first = Rules::transition($this->find($context, 'marek', ['cabin']), 'accept', Q::APPROVER, FALSE, $context, Q::NOW);
    $bookings = $this->replace($context->bookings, $first->booking);
    foreach ($first->declined as $declined) {
      $bookings = $this->replace($bookings, $declined);
    }
    $after = new Context(Q::thingList(), $bookings, Q::closures(), $context->settings);
    $second = Rules::transition($this->find($after, 'jonas', ['cabin']), 'accept', Q::APPROVER, FALSE, $after, Q::NOW);
    $this->assertSame(['given_to_another'], array_map(fn (Violation $v): string => $v->code, $second->violations));
  }

  /**
   * Lodge request is accepted as whole.
   */
  public function testLodgeRequestIsAcceptedAsWhole(): void {
    $context = $this->context();
    $priya = $this->find($context, 'priya', ['lyrebird', 'magpie']);
    $outcome = Rules::transition($priya, 'accept', Q::APPROVER, FALSE, $context, Q::NOW);
    $this->assertTrue($outcome->ok());
    $this->assertSame(['lyrebird', 'magpie'], $outcome->booking->things);
  }

  /**
   * Only approvers decide.
   */
  public function testOnlyApproversDecide(): void {
    $context = $this->context();
    $marek = $this->find($context, 'marek', ['cabin']);
    $codes = array_map(fn (Violation $v): string => $v->code, Rules::transition($marek, 'accept', 'rosa', FALSE, $context, Q::NOW)->violations);
    $this->assertSame(['not_approver'], $codes);
    $this->assertTrue(Rules::transition($marek, 'accept', 'rosa', TRUE, $context, Q::NOW)->ok());
  }

  /**
   * Approver cannot accept their own request.
   */
  public function testApproverCannotAcceptTheirOwnRequest(): void {
    $context = $this->context();
    $own = Rules::transition($this->ask(['cabin'], '2027-03-01', '2027-03-03', 2, Q::APPROVER), 'submit', Q::APPROVER, FALSE, $context, Q::NOW)->booking->with(['id' => 'own']);
    $codes = array_map(fn (Violation $v): string => $v->code, Rules::transition($own, 'accept', Q::APPROVER, FALSE, $context, Q::NOW)->violations);
    $this->assertSame(['self_approval'], $codes);
  }

  /**
   * Decline needs reason.
   */
  public function testDeclineNeedsReason(): void {
    $context = $this->context();
    $dev = $this->find($context, 'dev', ['hall']);
    $codes = array_map(fn (Violation $v): string => $v->code, Rules::transition($dev, 'decline', Q::APPROVER, FALSE, $context, Q::NOW)->violations);
    $this->assertSame(['reason_required'], $codes);
    $outcome = Rules::transition($dev, 'decline', Q::APPROVER, FALSE, $context, Q::NOW, 'The hall is being painted.');
    $this->assertSame('The hall is being painted.', $outcome->booking->reason);
  }

  /**
   * Member cancels before it starts.
   */
  public function testMemberCancelsBeforeItStarts(): void {
    $context = $this->context();
    $court = $this->find($context, Q::ME, ['court']);
    $outcome = Rules::transition($court, 'cancel', Q::ME, FALSE, $context, Q::NOW);
    $this->assertSame(Booking::CANCELLED, $outcome->booking->state);
    $this->assertSame(Q::ME, $outcome->booking->decidedBy);
    $this->assertSame('approvers', $outcome->mails[0]['to']);

    $codes = array_map(fn (Violation $v): string => $v->code, Rules::transition($court, 'cancel', Q::ME, FALSE, $context, '2027-02-11T18:00')->violations);
    $this->assertSame(['started'], $codes);
  }

  /**
   * Approver cancels with reason.
   */
  public function testApproverCancelsWithReason(): void {
    $context = $this->context();
    $tobias = $this->find($context, 'tobias', ['cabin']);
    $this->assertFalse(Rules::transition($tobias, 'cancel', Q::APPROVER, FALSE, $context, Q::NOW)->ok());
    $outcome = Rules::transition($tobias, 'cancel', Q::APPROVER, FALSE, $context, Q::NOW, 'Flooding on the river road.');
    $this->assertSame('member', $outcome->mails[0]['to']);
  }

  /**
   * Older request can be accepted after its window closes.
   */
  public function testOlderRequestCanBeAcceptedAfterItsWindowCloses(): void {
    // Asked within the window; accepted when its start is past "how far ahead".
    $context = $this->context();
    $dev = $this->find($context, 'dev', ['hall']);
    $this->assertTrue(Rules::transition($dev, 'accept', Q::APPROVER, FALSE, $context, Q::NOW)->ok());
    $this->assertSame([], Rules::validate($dev, $context, '2027-02-13T15:30', $dev));
    $moved = $dev->with(['start' => Q::at(13, 16)]);
    $this->assertSame(['past'], array_map(fn (Violation $v): string => $v->code, Rules::validate($moved, $context, '2027-02-13T16:30', $dev)));
  }

  /**
   * Changing confirmed booking that needs approval waits again.
   */
  public function testChangingConfirmedBookingThatNeedsApprovalWaitsAgain(): void {
    $context = $this->context();
    $rosa = $this->find($context, 'rosa', ['hall']);
    $outcome = Rules::transition($rosa, 'change', 'rosa', FALSE, $context, Q::NOW, changed: $rosa->with(['people' => 30]));
    $this->assertTrue($outcome->ok());
    $this->assertSame(Booking::WAITING, $outcome->booking->state);

    $court = $this->find($context, 'callum', ['court']);
    $later = $court->with(['start' => Q::at(13, 12), 'end' => Q::at(13, 14)]);
    $moved = Rules::transition($court, 'change', 'callum', FALSE, $context, Q::NOW, changed: $later);
    $this->assertSame(Booking::CONFIRMED, $moved->booking->state);
    $this->assertSame('changed', $moved->mails[0]['template']);

    // A waiting request that no longer needs approval is booked by a change.
    $waiting = $court->with(['state' => Booking::WAITING]);
    $booked = Rules::transition($waiting, 'change', 'callum', FALSE, $context, Q::NOW, changed: $later);
    $this->assertSame(Booking::CONFIRMED, $booked->booking->state);
    $this->assertSame('confirmed', $booked->mails[0]['template']);
  }

  /**
   * The first sample booking by a member for these things.
   */
  private function find(Context $context, string $member, array $things): Booking {
    foreach ($context->bookings as $booking) {
      if ($booking->member === $member && $booking->things === $things) {
        return $booking;
      }
    }
    $this->fail("No booking by $member for " . implode(', ', $things));
  }

  /**
   * The bookings with one replaced by its new version.
   */
  private function replace(array $bookings, Booking $new): array {
    return array_map(fn ($b) => $b->id === $new->id ? $new : $b, $bookings);
  }

  /**
   * Day can have several openings.
   */
  public function testDayCanHaveSeveralOpenings(): void {
    $hours = array_fill_keys(range(1, 7), [['08:00', '12:00'], ['13:00', '22:00']]);
    $hall = new Thing('hall', 'Hall', unit: 'hour', sleeps: 80, maxLength: 6, ahead: 'P6M', openHours: $hours);
    $context = new Context([$hall]);
    $this->assertSame([], $this->codes($this->ask(['hall'], '2027-02-16T13:00', '2027-02-16T15:00'), $context));
    $this->assertSame(['outside_hours'], $this->codes($this->ask(['hall'], '2027-02-16T11:00', '2027-02-16T14:00'), $context));
  }

  /**
   * A house booked whole or by the room, with one room for short stays only.
   */
  private function house(Booking ...$bookings): Context {
    return new Context([
      new Thing('house', 'House', unit: 'night', sleeps: 8, maxLength: 14, ahead: 'P6M', needsApproval: TRUE, approvers: [Q::APPROVER]),
      new Thing('attic', 'Attic', parent: 'house', sleeps: 2),
      new Thing('study', 'Study', parent: 'house', sleeps: 2, maxLength: 2),
    ], $bookings);
  }

  /**
   * A whole house and its rooms cannot be booked for the same nights.
   */
  public function testWholeAndPartClash(): void {
    $house = new Booking('1', ['house'], Q::day(16), Q::day(18), 'rosa', state: Booking::CONFIRMED);
    $attic = new Booking('2', ['attic'], Q::day(16), Q::day(18), 'jonas', state: Booking::CONFIRMED);
    $this->assertSame(['taken'], $this->codes($this->ask(['attic'], Q::day(17), Q::day(18)), $this->house($house)));
    $this->assertSame(['taken'], $this->codes($this->ask(['house'], Q::day(17), Q::day(18)), $this->house($attic)));
    $this->assertSame([], $this->codes($this->ask(['study'], Q::day(17), Q::day(18)), $this->house($attic)));

    // Accepting the whole house declines a request for one room.
    $whole = $house->with(['state' => Booking::WAITING]);
    $room = $attic->with(['state' => Booking::WAITING]);
    $outcome = Rules::transition($whole, 'accept', Q::APPROVER, FALSE, $this->house($whole, $room), Q::NOW);
    $this->assertSame(['2'], array_column($outcome->declined, 'id'));
  }

  /**
   * Every room's limits count, whichever is picked first.
   */
  public function testEveryRoomsLimitsCount(): void {
    foreach ([['attic', 'study'], ['study', 'attic']] as $rooms) {
      $this->assertSame(['too_long'], $this->codes($this->ask($rooms, Q::day(16), Q::day(19)), $this->house()));
      $this->assertSame([], $this->codes($this->ask($rooms, Q::day(16), Q::day(18)), $this->house()));
    }
    // A limit both rooms share is reported once.
    $this->assertSame(['past'], $this->codes($this->ask(['attic', 'study'], Q::day(8), Q::day(9)), $this->house()));
    // Also when they differ in something the message does not say.
    $rooms = new Context([
      new Thing('house', 'House', unit: 'night', maxLength: 2, ahead: 'P6M'),
      new Thing('attic', 'Attic', parent: 'house'),
      new Thing('study', 'Study', parent: 'house', minLength: 2),
    ]);
    $this->assertSame(['too_long'], $this->codes($this->ask(['attic', 'study'], Q::day(16), Q::day(19)), $rooms));
  }

  /**
   * An approver can cancel their own stay after it starts, with a reason.
   */
  public function testApproverCancelsTheirOwnAfterItStarts(): void {
    $own = new Booking('1', ['attic'], Q::day(8), Q::day(12), Q::APPROVER, state: Booking::CONFIRMED);
    $cancel = fn (Booking $b, ?string $reason): Outcome => Rules::transition($b, 'cancel', $b->member, FALSE, $this->house($b), Q::NOW, $reason);
    $this->assertSame('reason_required', $cancel($own, NULL)->violations[0]->code);
    $this->assertSame(Booking::CANCELLED, $cancel($own, 'Going home early.')->booking->state);
    $this->assertSame('started', $cancel($own->with(['member' => 'rosa']), 'Going home early.')->violations[0]->code);
  }

  /**
   * A refusal names other people's dates only as far as was asked.
   */
  #[TestWith(['confirmed', 'taken'])]
  #[TestWith(['waiting', 'held'])]
  public function testRefusalNamesOnlyTheAskedDates(string $state, string $code): void {
    $theirs = fn (string $room, int $from, int $to, string $member = 'rosa'): Booking => new Booking($room . $from, [$room], Q::day($from), Q::day($to), $member, state: $state);
    $said = function (Booking $request, Booking ...$others): array {
      $context = $this->house(...$others);
      $context = new Context($context->things, $context->bookings, [], new Settings(waitingHoldsDates: TRUE));
      return array_map(
        fn (Violation $v): array => [$v->code, $v->params['@start'], $v->params['@end']],
        array_values(array_filter(Rules::validate($request, $context, Q::NOW), fn (Violation $v): bool => isset($v->params['@start']))),
      );
    };
    $long = $theirs('attic', 12, 19);
    $this->assertSame([[$code, Q::day(14), Q::day(15)]], $said($this->ask(['attic'], Q::day(14), Q::day(15)), $long));
    $this->assertSame([[$code, Q::day(12), Q::day(13)]], $said($this->ask(['attic'], Q::day(10), Q::day(13)), $long));

    // A long request does not list who comes and goes either.
    $next = $theirs('attic', 19, 21, 'callum');
    $later = $theirs('attic', 23, 24, 'callum');
    $this->assertSame([
      [$code, Q::day(12), Q::day(21)],
      [$code, Q::day(23), Q::day(24)],
    ], $said($this->ask(['attic'], Q::day(10), Q::day(26)), $later, $next, $long));

    // People see all of their own.
    $own = $state === 'waiting' ? 'own_waiting' : 'taken';
    $this->assertSame([[$own, Q::day(12), Q::day(19)]], $said($this->ask(['attic'], Q::day(14), Q::day(15)), $theirs('attic', 12, 19, Q::ME)));
  }

}
