<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * The booking rules: one check and one state change, both pure.
 *
 * Every write path calls these: the form, JSON:API and the retry after a
 * lock. They read only what they are given and change nothing.
 */
final class Rules {

  /**
   * The reason given to a request declined because another was accepted.
   */
  public const string CLASH_REASON = 'Someone else was given these dates.';

  /**
   * Lists the rules a request breaks.
   *
   * @param Booking $request
   *   The request, new or changed.
   * @param Context $context
   *   The things, bookings and closures it may touch.
   * @param string $now
   *   The club-local moment, "YYYY-MM-DDTHH:MM".
   * @param Booking|null $previous
   *   The booking as saved, when this is a change to it. Limits such as how
   *   far ahead are checked again only when the dates, things or people
   *   change, so an approver can still accept an older request.
   *
   * @return Violation[]
   *   Empty when the request may be made.
   */
  public static function validate(Booking $request, Context $context, string $now, ?Booking $previous = NULL): array {
    $violations = [];
    $things = self::things($request, $context, $violations);
    if ($violations !== []) {
      return $violations;
    }
    $unit = $context->rule($things[0], 'unit');

    if (!Time::valid($request->start, $unit) || !Time::valid($request->end, $unit)) {
      $format = $unit === 'hour' ? 'YYYY-MM-DDTHH:MM' : 'YYYY-MM-DD';
      return [new Violation('bad_format', 'Start and end must look like @format.', ['@format' => $format])];
    }
    if ($request->end <= $request->start) {
      return [new Violation('end_before_start', 'The end must come after the start.')];
    }

    $limits = [];
    if (!$previous instanceof Booking || self::changed($previous, $request)) {
      // Each room may have its own limits, and all of them count.
      foreach ($things as $thing) {
        $limits[] = self::checkLength($request, $context, $thing, $unit);
        $limits[] = self::checkWhen($request, $context, $thing, $unit, $now);
        $limits[] = self::checkQuota($request, $context, $thing, $unit);
        $limits[] = self::checkTurn($request, $context, $thing, $now);
      }
      $limits[] = self::checkPeople($request, $context, $things);
    }
    return array_merge(
      // Rooms that share a limit break it once, not once each.
      array_values(array_unique(array_merge(...$limits), SORT_REGULAR)),
      self::checkClosures($request, $context, $things),
      self::checkClashes($request, $context),
    );
  }

  /**
   * Whether a change touches the dates, things or people.
   */
  public static function changed(Booking $before, Booking $after): bool {
    $sorted = function (Booking $b): array {
      $list = array_values(array_unique($b->things));
      sort($list);
      return $list;
    };
    return $before->start !== $after->start
      || $before->end !== $after->end
      || $before->people !== $after->people
      || $sorted($before) !== $sorted($after);
  }

  /**
   * Lists the waiting requests by other members that want the same time.
   *
   * They may all be asked for. An approver then picks one.
   *
   * @return Booking[]
   *   The other requests.
   */
  public static function competing(Booking $request, Context $context): array {
    return array_values(array_filter(
      $context->bookings,
      fn (Booking $other): bool => $other->id !== $request->id
        && $other->state === Booking::WAITING
        && $other->member !== $request->member
        && $context->clash($request, $other),
    ));
  }

  /**
   * Moves a booking from one state to the next.
   *
   * @param Booking $booking
   *   The booking or request.
   * @param string $action
   *   One of 'submit', 'change', 'accept', 'decline' or 'cancel'.
   * @param string $actor
   *   The user id doing it.
   * @param bool $is_admin
   *   Whether that user may do anything.
   * @param Context $context
   *   The things, bookings and closures it may touch.
   * @param string $now
   *   The club-local moment, "YYYY-MM-DDTHH:MM".
   * @param string|null $reason
   *   Why, for a decline or for a cancel by someone else.
   * @param Booking|null $changed
   *   For 'change': the booking with the member's new values.
   */
  public static function transition(Booking $booking, string $action, string $actor, bool $is_admin, Context $context, string $now, ?string $reason = NULL, ?Booking $changed = NULL): Outcome {
    return match ($action) {
      'submit' => self::submit($booking, $context, $now),
      'change' => self::change($booking, $changed ?? $booking, $actor, $is_admin, $context, $now),
      'accept' => self::accept($booking, $actor, $is_admin, $context, $now),
      'decline' => self::decline($booking, $actor, $is_admin, $context, $now, $reason),
      'cancel' => self::cancel($booking, $actor, $is_admin, $context, $now, $reason),
      default => self::fail($booking, 'unknown_action', 'There is no action called @action.', ['@action' => $action]),
    };
  }

  /**
   * Makes a request: confirmed at once, or waiting for an approver.
   */
  private static function submit(Booking $booking, Context $context, string $now): Outcome {
    $violations = self::validate($booking, $context, $now);
    if ($violations !== []) {
      return new Outcome($booking, $violations);
    }
    $needs_approval = self::needsApproval($booking, $context);
    $saved = $booking->with([
      'state' => $needs_approval ? Booking::WAITING : Booking::CONFIRMED,
      'askedAt' => $now,
    ]);
    $mail = $needs_approval
      ? ['to' => 'approvers', 'template' => 'requested', 'booking' => $saved]
      : ['to' => 'member', 'template' => 'confirmed', 'booking' => $saved];
    return new Outcome($saved, mails: [$mail]);
  }

  /**
   * Changes a waiting or confirmed booking.
   *
   * A change that needs approval waits for it again, even when it was
   * confirmed. Without a change to the dates, things or people, the state
   * stays as it was.
   */
  private static function change(Booking $booking, Booking $changed, string $actor, bool $is_admin, Context $context, string $now): Outcome {
    if (!in_array($booking->state, [Booking::WAITING, Booking::CONFIRMED], TRUE)) {
      return self::fail($booking, 'not_active', 'Only a waiting or confirmed booking can be changed.');
    }
    if ($actor !== $booking->member && !$is_admin) {
      return self::fail($booking, 'not_owner', 'Only the member who asked can change it.');
    }
    $changed = $changed->with([
      'id' => $booking->id,
      'member' => $booking->member,
      'state' => $booking->state,
      'askedAt' => $booking->askedAt,
    ]);
    $violations = self::validate($changed, $context, $now, $booking);
    if ($violations !== []) {
      return new Outcome($booking, $violations);
    }
    if (!self::changed($booking, $changed)) {
      return new Outcome($changed);
    }
    $needs_approval = self::needsApproval($changed, $context);
    if (!$needs_approval) {
      $saved = $changed->with(['state' => Booking::CONFIRMED]);
      // A request that was waiting is booked now, so it is not only a change.
      $template = $booking->state === Booking::CONFIRMED ? 'changed' : 'confirmed';
      return new Outcome($saved, mails: [['to' => 'member', 'template' => $template, 'booking' => $saved]]);
    }
    $saved = $changed->with([
      'state' => Booking::WAITING,
      'askedAt' => $now,
      'decidedBy' => NULL,
      'decidedAt' => NULL,
    ]);
    return new Outcome($saved, mails: [['to' => 'approvers', 'template' => 'requested', 'booking' => $saved]]);
  }

  /**
   * Accepts a waiting request, and declines the ones it clashes with.
   */
  private static function accept(Booking $booking, string $actor, bool $is_admin, Context $context, string $now): Outcome {
    if ($booking->state === Booking::DECLINED && $booking->reason === self::CLASH_REASON) {
      return self::fail($booking, 'given_to_another', 'These dates were just given to another request, so this one was declined.');
    }
    if ($booking->state !== Booking::WAITING) {
      return self::fail($booking, 'not_waiting', 'Only a request that is waiting can be accepted.');
    }
    if ($denied = self::checkApprover($booking, $actor, $is_admin, $context, TRUE)) {
      return new Outcome($booking, $denied);
    }
    $things = array_map(fn (string $id) => $context->things[$id], $booking->things);
    $violations = array_merge(
      self::checkClosures($booking, $context, $things),
      self::checkOvertaken($booking, $context),
    );
    if (!$context->settings->quotaCountsWaiting) {
      // Several requests could wait at once, so the limit counts from here.
      $unit = $context->rule($things[0], 'unit');
      $over = array_map(fn (Thing $t): array => self::checkQuota($booking, $context, $t, $unit, TRUE), $things);
      $violations = array_merge($violations, array_values(array_unique(array_merge(...$over), SORT_REGULAR)));
    }
    if ($violations !== []) {
      return new Outcome($booking, $violations);
    }

    $saved = $booking->with([
      'state' => Booking::CONFIRMED,
      'decidedBy' => $actor,
      'decidedAt' => $now,
    ]);
    $mails = [['to' => 'member', 'template' => 'confirmed', 'booking' => $saved]];
    $declined = [];
    if ($context->settings->onAccept === Settings::ON_ACCEPT_DECLINE_CLASHES) {
      foreach (self::competing($saved, $context) as $other) {
        $loser = $other->with([
          'state' => Booking::DECLINED,
          'decidedBy' => $actor,
          'decidedAt' => $now,
          'reason' => self::CLASH_REASON,
        ]);
        $declined[] = $loser;
        $mails[] = ['to' => 'member', 'template' => 'declined', 'booking' => $loser];
      }
    }
    return new Outcome($saved, declined: $declined, mails: $mails);
  }

  /**
   * Declines a waiting request, with a reason the member sees.
   */
  private static function decline(Booking $booking, string $actor, bool $is_admin, Context $context, string $now, ?string $reason): Outcome {
    if ($booking->state !== Booking::WAITING) {
      return self::fail($booking, 'not_waiting', 'Only a request that is waiting can be declined.');
    }
    if ($denied = self::checkApprover($booking, $actor, $is_admin, $context, FALSE)) {
      return new Outcome($booking, $denied);
    }
    if (trim((string) $reason) === '') {
      return self::fail($booking, 'reason_required', 'Say why, so the member knows.');
    }
    $saved = $booking->with([
      'state' => Booking::DECLINED,
      'decidedBy' => $actor,
      'decidedAt' => $now,
      'reason' => $reason,
    ]);
    return new Outcome($saved, mails: [['to' => 'member', 'template' => 'declined', 'booking' => $saved]]);
  }

  /**
   * Cancels a booking or request.
   *
   * The member may cancel their own until it starts. An approver or an admin
   * may cancel any at any time, with a reason the member sees.
   */
  private static function cancel(Booking $booking, string $actor, bool $is_admin, Context $context, string $now, ?string $reason): Outcome {
    if (!$booking->isLive()) {
      return self::fail($booking, 'not_active', 'Only a live booking can be cancelled.');
    }
    $first = $context->things[$booking->things[0]];
    $unit = $context->rule($first, 'unit');

    $started = Time::startMoment($booking->start, $unit, $context->rule($first, 'startTime')) <= $now;
    $approver = self::checkApprover($booking, $actor, $is_admin, $context, FALSE) === [];
    if ($actor === $booking->member && !$is_admin && (!$started || !$approver)) {
      if ($started) {
        return self::fail($booking, 'started', 'It has started, so it can no longer be cancelled.');
      }
      $saved = $booking->with(['state' => Booking::CANCELLED, 'decidedBy' => $actor, 'decidedAt' => $now]);
      return new Outcome($saved, mails: [['to' => 'approvers', 'template' => 'member_cancelled', 'booking' => $saved]]);
    }

    if ($denied = self::checkApprover($booking, $actor, $is_admin, $context, FALSE)) {
      return new Outcome($booking, $denied);
    }
    if (trim((string) $reason) === '') {
      return self::fail($booking, 'reason_required', 'Say why, so the member knows.');
    }
    $saved = $booking->with([
      'state' => Booking::CANCELLED,
      'decidedBy' => $actor,
      'decidedAt' => $now,
      'reason' => $reason,
    ]);
    return new Outcome($saved, mails: [['to' => 'member', 'template' => 'cancelled', 'booking' => $saved]]);
  }

  /**
   * Whether any of a booking's things needs approval, on any of its dates.
   */
  private static function needsApproval(Booking $booking, Context $context): bool {
    foreach ($booking->things as $id) {
      foreach (Time::dates($booking->start, $booking->end) as $date) {
        if ($context->rule($context->things[$id], 'needsApproval', $date)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Resolves a request's things, checking they can be booked together.
   *
   * @param Booking $request
   *   The request.
   * @param Context $context
   *   The things, bookings and closures it may touch.
   * @param Violation[] $violations
   *   Filled with what is wrong.
   *
   * @return Thing[]
   *   The things, or nothing when something is wrong.
   */
  private static function things(Booking $request, Context $context, array &$violations): array {
    if (!$request->things) {
      $violations[] = new Violation('no_things', 'Pick something to book.');
      return [];
    }
    $things = [];
    foreach (array_unique($request->things) as $id) {
      if (!isset($context->things[$id])) {
        $violations[] = new Violation('unknown_thing', 'There is nothing to book with the id @id.', ['@id' => $id]);
        continue;
      }
      $thing = $context->things[$id];
      if (!$thing->bookable) {
        $violations[] = new Violation('not_bookable', '@thing is booked by its parts, not as a whole.', ['@thing' => $thing->label]);
      }
      $things[] = $thing;
    }
    if ($violations !== []) {
      return [];
    }
    $units = array_unique(array_map(fn (Thing $t): mixed => $context->rule($t, 'unit'), $things));
    $parents = array_unique(array_map(fn (Thing $t): string => (string) $t->parent, $things));
    if (count($things) > 1 && (count($units) > 1 || count($parents) > 1 || $parents[0] === '')) {
      $violations[] = new Violation('mixed_things', 'Several things can only be booked together when they are rooms of one place.');
      return [];
    }
    return $things;
  }

  /**
   * Checks the shortest and longest booking.
   */
  private static function checkLength(Booking $request, Context $context, Thing $first, string $unit): array {
    $length = Time::length($request->start, $request->end, $unit);
    if ($length === NULL) {
      return [new Violation('not_whole_hours', 'Book whole hours.')];
    }
    $min = $context->rule($first, 'minLength', $request->start);
    $max = $context->rule($first, 'maxLength', $request->start);
    $step = max(1, (int) $context->rule($first, 'lengthStep', $request->start));
    // Each only has what its message says, so rooms with the same limit match.
    $units = ['@unit' => $unit, '@units' => self::units($unit, 2)];
    if ($length < $min) {
      return [new Violation('too_short', 'The shortest booking is @min @units.', ['@min' => $min] + $units)];
    }
    if ($length > $max) {
      return [new Violation('too_long', 'The longest booking is @max @units.', ['@max' => $max] + $units)];
    }
    if ($length % $step !== 0) {
      return [new Violation('length_step', 'Book in blocks of @step @units.', ['@step' => $step] + $units)];
    }
    return [];
  }

  /**
   * Checks when a request starts.
   *
   * Not past, not too soon or too far ahead, and inside opening hours. A stay
   * or hire also starts and ends on the right days of the week.
   */
  private static function checkWhen(Booking $request, Context $context, Thing $first, string $unit, string $now): array {
    $violations = [];
    $today = Time::date($now);
    $starts = Time::startMoment($request->start, $unit, $context->rule($first, 'startTime'));
    $start_date = Time::date($request->start);

    if ($starts <= $now) {
      $violations[] = new Violation('past', 'That time has already started.');
    }
    elseif ($start_date < Time::addDays($today, (int) $context->rule($first, 'leadDays', $request->start))) {
      $days = $context->rule($first, 'leadDays', $request->start);
      $violations[] = new Violation('too_soon', 'Book at least @days days ahead.', ['@days' => $days]);
    }
    $last = Time::addPeriod($today, $context->rule($first, 'ahead', $request->start));
    if ($start_date > $last) {
      $violations[] = new Violation('too_far_ahead', 'You can book up to @date.', ['@date' => $last]);
    }

    if ($unit === 'hour') {
      if (Time::date($request->end) !== $start_date) {
        $violations[] = new Violation('crosses_days', 'A booking by the hour starts and ends on the same day.');
        return $violations;
      }
      $open = ($context->rule($first, 'openHours', $request->start) ?? [])[Time::weekday($request->start)] ?? NULL;
      // A day has one opening, [open, close], or several, such as around lunch.
      $ranges = $open === NULL ? [] : (is_array($open[0]) ? $open : [$open]);
      $fits = array_filter($ranges, fn (array $r): bool => Time::clock($request->start) >= $r[0] && Time::clock($request->end) <= $r[1]);
      if (!$ranges) {
        $violations[] = new Violation('not_open', '@thing is not open that day.', ['@thing' => $first->label]);
      }
      elseif ($fits === []) {
        $hours = implode(', ', array_map(fn (array $r): string => $r[0] . '-' . $r[1], $ranges));
        $violations[] = new Violation('outside_hours', '@thing is open @hours.', [
          '@thing' => $first->label,
          '@hours' => $hours,
          '@open' => $ranges[0][0],
          '@close' => end($ranges)[1],
        ]);
      }
      return $violations;
    }

    $starts_on = $context->rule($first, 'arrivalDays', $request->start);
    if ($starts_on !== NULL && !in_array(Time::weekday($request->start), $starts_on, TRUE)) {
      $violations[] = new Violation('arrival_day', '@thing cannot start on that day of the week.', [
        '@thing' => $first->label,
        '@days' => implode(',', $starts_on),
      ]);
    }
    // A stay ends on the day they leave. A hire by the day ends after its last
    // day, so its last day is the one before the end.
    $last_day = $unit === 'night' ? $request->end : Time::addDays($request->end, -1);
    $ends_on = $context->rule($first, 'departureDays', $request->start);
    if ($ends_on !== NULL && !in_array(Time::weekday($last_day), $ends_on, TRUE)) {
      $violations[] = new Violation('departure_day', '@thing cannot end on that day of the week.', [
        '@thing' => $first->label,
        '@days' => implode(',', $ends_on),
      ]);
    }
    return $violations;
  }

  /**
   * Checks a member's limit for a place in a period.
   *
   * Counts their live bookings of the same family that start in the same
   * period, with this one. Waiting requests count unless the club says not. A
   * limit for each season is for the year when no season applies.
   *
   * An approver reads other words than the member who asks.
   */
  private static function checkQuota(Booking $request, Context $context, Thing $first, string $unit, bool $accepting = FALSE): array {
    $max = $context->rule($first, 'quotaMax', $request->start);
    if ($max === NULL) {
      return [];
    }
    $counts_units = $context->rule($first, 'quotaUnit', $request->start) !== 'bookings';
    $period = $context->rule($first, 'quotaPeriod', $request->start);
    $season = $period === 'season' ? $context->season($first, $request->start) : NULL;
    if ($period === 'season' && !$season instanceof Season) {
      $period = 'year';
    }
    $size = fn (Booking $b): int => $counts_units ? (int) Time::length($b->start, $b->end, $unit) : 1;
    $used = 0;
    foreach (self::membersOthers($request, $context, $context->root($first)) as $other) {
      $same = $season instanceof Season
        ? self::inSeason($other, $season, $season->startOf($request->start), $first, $context)
        : self::samePeriod($request->start, $other->start, $period);
      if ($same) {
        $used += $size($other);
      }
    }
    if ($used + $size($request) <= $max) {
      return [];
    }
    $params = [
      '@max' => $max,
      '@units' => $counts_units ? self::units($unit, 2) : 'bookings',
      '@unit' => $counts_units ? $unit : 'booking',
      '@period' => $season instanceof Season ? $season->label : $period,
      '@used' => $used,
    ];
    return [
      $accepting
        ? new Violation('over_quota', 'This member already has @used of up to @max @units each @period, so it can only be declined.', $params)
        : new Violation('quota', 'Up to @max @units each @period. You already have @used.', $params),
    ];
  }

  /**
   * Lists the member's other bookings that count towards their limit.
   *
   * @param Booking $request
   *   The request.
   * @param Context $context
   *   The things, bookings and closures it may touch.
   * @param string $root
   *   The thing at the top of the family the limit is for.
   *
   * @return Booking[]
   *   Their live bookings of that family.
   */
  private static function membersOthers(Booking $request, Context $context, string $root): array {
    $in_family = fn (string $id): bool => isset($context->things[$id]) && $context->root($context->things[$id]) === $root;
    return array_filter(
      $context->bookings,
      fn (Booking $other): bool => $other->member === $request->member
        && ($other->id === NULL || $other->id !== $request->id)
        && $other->isLive()
        && ($other->state !== Booking::WAITING || $context->settings->quotaCountsWaiting)
        && array_filter($other->things, $in_family) !== [],
    );
  }

  /**
   * Whether a booking counts in the season that starts on a date.
   *
   * Where a thing's seasons overlap, it counts in the first one only.
   */
  private static function inSeason(Booking $booking, Season $season, string $from, Thing $thing, Context $context): bool {
    return $context->season($thing, $booking->start)?->id === $season->id && $season->startOf($booking->start) === $from;
  }

  /**
   * Whether two bookings start in the same week, month or year.
   */
  private static function samePeriod(string $a, string $b, string $period): bool {
    $format = match ($period) {
      'month' => 'Y-m',
      // The ISO year, so a week over new year stays in one piece.
      'week' => 'o-W',
      default => 'Y',
    };
    $name = fn (string $start): string => (new \DateTimeImmutable(Time::date($start)))->format($format);
    return $name($a) === $name($b);
  }

  /**
   * Checks no date is in a season kept for someone else's turn.
   */
  private static function checkTurn(Booking $request, Context $context, Thing $first, string $now): array {
    // The turn moves on each year, so one year of dates is not enough. A
    // longer booking than this is refused for its length.
    $limit = max(366, (int) $context->rule($first, 'maxLength', $request->start));
    foreach (Time::dates($request->start, $request->end, $limit) as $date) {
      $season = $context->season($first, $date);
      if (!$season instanceof Season) {
        continue;
      }
      $from = $season->startOf($date);
      $opens = $season->opensOn($from);
      if (in_array($season->turn($from), [NULL, $request->member], TRUE) || Time::date($now) >= $opens) {
        continue;
      }
      // Whose turn it is stays out of the message, which anyone may cause.
      return [
        new Violation('not_your_turn', "@season is someone else's turn until @date.", [
          '@season' => $season->label,
          '@date' => $opens,
        ]),
      ];
    }
    return [];
  }

  /**
   * A member's past share of each season at a place, newest first.
   *
   * For approvers weighing up requests. Counts confirmed bookings of the
   * place that started in each season that has begun.
   *
   * @param string $member
   *   The user id.
   * @param Thing $thing
   *   A thing at the place.
   * @param Context $context
   *   The place's things and bookings.
   * @param string $now
   *   The club-local moment, "YYYY-MM-DDTHH:MM".
   * @param int $years
   *   How many of each season to list.
   *
   * @return array<int, array{season: string, from: string, units: int, bookings: int, turn: bool}>
   *   One row for each season.
   */
  public static function history(string $member, Thing $thing, Context $context, string $now, int $years = 5): array {
    $unit = $context->rule($thing, 'unit');
    $root = $context->root($thing);
    $theirs = array_filter($context->bookings, fn (Booking $b): bool => $b->member === $member
      && $b->state === Booking::CONFIRMED
      && isset($context->things[$b->things[0]])
      && $context->root($context->things[$b->things[0]]) === $root);
    $rows = [];
    foreach ($context->seasons($thing) as $season) {
      $latest = (int) substr($now, 0, 4);
      // This year's may not have begun yet.
      $latest -= sprintf('%04d-%s', $latest, $season->start) > Time::date($now) ? 1 : 0;
      for ($year = $latest; $year > $latest - $years; $year--) {
        $from = sprintf('%04d-%s', $year, $season->start);
        $in_season = array_filter($theirs, fn (Booking $b): bool => self::inSeason($b, $season, $from, $thing, $context));
        $rows[] = [
          'season' => $season->label,
          'from' => $from,
          'units' => array_sum(array_map(fn (Booking $b): int => (int) Time::length($b->start, $b->end, $unit), $in_season)),
          'bookings' => count($in_season),
          'turn' => $season->turn($from) === $member,
        ];
      }
    }
    usort($rows, fn (array $a, array $b): int => $b['from'] <=> $a['from']);
    return $rows;
  }

  /**
   * Checks the number of people against what the things take.
   *
   * @param Booking $request
   *   The request.
   * @param Context $context
   *   The things, bookings and closures it may touch.
   * @param Thing[] $things
   *   The things it is for.
   */
  private static function checkPeople(Booking $request, Context $context, array $things): array {
    if ($request->people < 1) {
      return [new Violation('no_people', 'Say how many people.')];
    }
    $sleeps = array_sum(array_map(fn (Thing $t): int => (int) $context->rule($t, 'sleeps'), $things));
    if ($request->people > $sleeps) {
      return [new Violation('too_many_people', 'Up to @sleeps people.', ['@sleeps' => $sleeps])];
    }
    return [];
  }

  /**
   * Checks the request against the club's closures.
   *
   * @param Booking $request
   *   The request.
   * @param Context $context
   *   The things, bookings and closures it may touch.
   * @param Thing[] $things
   *   The things it is for.
   */
  private static function checkClosures(Booking $request, Context $context, array $things): array {
    $ids = array_merge(...array_map($context->lineage(...), $things));
    $violations = [];
    foreach ($context->closures as $closure) {
      if (in_array($closure->thing, $ids, TRUE) && Time::overlaps($request->start, $request->end, $closure->start, $closure->end)) {
        $public = $context->settings->closureReasonPublic && $closure->reason !== '';
        $violations[] = new Violation(
          'closed',
          $public ? 'Closed from @start to @end: @reason.' : 'Closed from @start to @end.',
          ['@start' => $closure->start, '@end' => $closure->end, '@reason' => $public ? $closure->reason : ''],
        );
      }
    }
    return $violations;
  }

  /**
   * Checks the request against confirmed bookings and the member's own.
   *
   * Someone else's dates are named only as far as the request reaches, and as
   * one stretch where they touch, so nobody learns when others come and go.
   */
  private static function checkClashes(Booking $request, Context $context): array {
    $violations = [];
    $theirs = ['taken' => [], 'held' => []];
    foreach ($context->bookings as $other) {
      if ($other->id !== NULL && $other->id === $request->id || !$context->clash($request, $other)) {
        continue;
      }
      $own = $other->member === $request->member;
      $params = ['@start' => $other->start, '@end' => $other->end];
      $shared = [max($request->start, $other->start), min($request->end, $other->end)];
      if ($other->holds()) {
        if ($own) {
          $violations[] = new Violation('taken', 'Taken from @start to @end.', $params);
        }
        else {
          $theirs['taken'][] = $shared;
        }
      }
      elseif ($other->state === Booking::WAITING && $own) {
        $violations[] = new Violation('own_waiting', 'You already asked for @start to @end. Cancel that request first.', $params + ['@id' => $other->id]);
      }
      elseif ($other->state === Booking::WAITING && $context->settings->waitingHoldsDates) {
        $theirs['held'][] = $shared;
      }
    }
    foreach (['taken' => 'Taken from @start to @end.', 'held' => 'Someone has asked for @start to @end.'] as $code => $message) {
      foreach (Time::join($theirs[$code]) as [$start, $end]) {
        $violations[] = new Violation($code, $message, ['@start' => $start, '@end' => $end]);
      }
    }
    return $violations;
  }

  /**
   * Checks a waiting request is still free to accept.
   *
   * A request someone else's confirmed booking has since overtaken can only
   * be declined. It has its own code so the queue can say so.
   */
  private static function checkOvertaken(Booking $request, Context $context): array {
    foreach ($context->bookings as $other) {
      if ($other->id !== $request->id && $other->holds() && $context->clash($request, $other)) {
        return [
          new Violation('overtaken', 'These dates are now taken from @start to @end, so it can only be declined.', [
            '@start' => $other->start,
            '@end' => $other->end,
          ]),
        ];
      }
    }
    return [];
  }

  /**
   * Checks the actor may decide on every thing in a booking.
   */
  private static function checkApprover(Booking $booking, string $actor, bool $is_admin, Context $context, bool $accepting): array {
    if ($is_admin) {
      return [];
    }
    foreach ($booking->things as $id) {
      $thing = $context->things[$id];
      if (!in_array($actor, $context->approvers($thing), TRUE)) {
        return [new Violation('not_approver', 'Only an approver for @thing can do that.', ['@thing' => $thing->label])];
      }
      if ($accepting && $actor === $booking->member && !$context->rule($thing, 'allowSelfApproval')) {
        return [new Violation('self_approval', 'Another approver has to accept your own request.')];
      }
    }
    return [];
  }

  /**
   * Builds a failed outcome with one violation.
   */
  private static function fail(Booking $booking, string $code, string $message, array $params = []): Outcome {
    return new Outcome($booking, [new Violation($code, $message, $params)]);
  }

  /**
   * The word for a unit.
   */
  private static function units(string $unit, int $count): string {
    $word = ['hour' => 'hour', 'day' => 'day', 'night' => 'night'][$unit];
    return $count === 1 ? $word : $word . 's';
  }

}
