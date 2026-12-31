<?php

declare(strict_types=1);

namespace Drupal\keyholder;

use Drupal\keyholder\Rules\Booking;
use Drupal\keyholder\Rules\Closure;
use Drupal\keyholder\Rules\Context;
use Drupal\keyholder\Rules\Outcome;
use Drupal\keyholder\Rules\Rules;
use Drupal\keyholder\Rules\Season;
use Drupal\keyholder\Rules\Settings;
use Drupal\keyholder\Rules\Thing;
use Drupal\keyholder\Rules\Time;
use Drupal\keyholder\Rules\Violation;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads bookings, things and closures from nodes for the rules.
 *
 * This is the only class that knows the content model. The rules work on
 * plain objects, so another storage needs another store and nothing else.
 */
final readonly class BookingStore {

  /**
   * The cache tag on every thing, cleared when any booking changes. */
  public const string CACHE_TAG = 'keyholder:availability';

  /**
   * How many seconds to wait for other bookings of the same things. */
  private const int LOCK_WAIT = 10;

  public function __construct(
    private EntityTypeManagerInterface $entityTypeManager,
    private ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'lock')]
    private LockBackendInterface $lock,
    private TimeInterface $time,
    private Connection $database,
  ) {}

  /**
   * The timezone every time is in.
   */
  public function timezone(): string {
    return $this->configFactory->get('keyholder.settings')->get('timezone')
      ?: $this->configFactory->get('system.date')->get('timezone.default')
      ?: 'UTC';
  }

  /**
   * Whether an account approves at least one thing a booking is for.
   */
  public function approvesAny(NodeInterface $booking, AccountInterface $account): bool {
    $ids = array_column($booking->get('keyholder_things')->getValue(), 'target_id');
    if (!$ids || $account->isAnonymous()) {
      return FALSE;
    }
    $context = $this->context($ids);
    foreach ($ids as $id) {
      $thing = $context->things[(string) $id] ?? NULL;
      if ($thing && in_array((string) $account->id(), array_map(strval(...), $context->approvers($thing)), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether an account approves every thing a booking is for.
   */
  public function approvesAll(NodeInterface $booking, AccountInterface $account): bool {
    $ids = array_column($booking->get('keyholder_things')->getValue(), 'target_id');
    if (!$ids || $account->isAnonymous()) {
      return FALSE;
    }
    $context = $this->context($ids);
    foreach ($ids as $id) {
      $thing = $context->things[(string) $id] ?? NULL;
      if (!$thing || !in_array((string) $account->id(), array_map(strval(...), $context->approvers($thing)), TRUE)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The ids of the things an account approves.
   *
   * @return int[]
   *   Things that name the account, and their parts that name nobody.
   */
  public function approvedBy(AccountInterface $account): array {
    if (!$this->hasField('keyholder_approvers')) {
      return [];
    }
    $things = fn (): QueryInterface => $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(FALSE)->condition('type', 'keyholder_thing');
    $named = $things()->condition('keyholder_approvers', $account->id())->execute();
    $parts = $named === [] ? [] : $things()->condition('keyholder_part_of', $named, 'IN')->notExists('keyholder_approvers')->execute();
    return array_map(intval(...), array_values(array_unique(array_merge($named, $parts))));
  }

  /**
   * Whether a thing is part of a part. Only one level is allowed.
   */
  public function nestsTooDeep(NodeInterface $thing): bool {
    $parent = $thing->get('keyholder_part_of')->target_id;
    if (!$parent) {
      return FALSE;
    }
    if ((string) $parent === (string) $thing->id()) {
      return TRUE;
    }
    $above = $this->loadThings([$parent])[$parent] ?? NULL;
    if ($above !== NULL && !$above->get('keyholder_part_of')->isEmpty()) {
      return TRUE;
    }
    return !$thing->isNew() && $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'keyholder_thing')
      ->condition('keyholder_part_of', $thing->id())
      ->range(0, 1)
      ->execute() !== [];
  }

  /**
   * Whether an account approves a thing.
   */
  public function approves(NodeInterface $thing, AccountInterface $account): bool {
    $context = $this->context([(string) $thing->id()]);
    $known = $context->things[(string) $thing->id()] ?? NULL;
    return $known !== NULL && $account->isAuthenticated() && in_array((string) $account->id(), array_map(strval(...), $context->approvers($known)), TRUE);
  }

  /**
   * The moment the guests of a booking leave, "YYYY-MM-DDTHH:MM".
   */
  public function endMoment(Booking $booking): string {
    $context = $this->context($booking->things);
    $thing = $context->things[$booking->things[0] ?? ''] ?? NULL;
    if ($thing === NULL) {
      return $booking->end;
    }
    $unit = $context->rule($thing, 'unit');
    // A day booking ends at midnight, after its last day.
    return Time::startMoment($booking->end, $unit, $unit === 'night' ? $context->rule($thing, 'endTime') : '00:00');
  }

  /**
   * Whether an account takes turns at a season, or approves its things.
   */
  public function sharesTurns(NodeInterface $season, AccountInterface $account): bool {
    $id = (string) $account->id();
    if (in_array($id, array_map(strval(...), array_column($season->get('keyholder_rotation')->getValue(), 'target_id')), TRUE)) {
      return TRUE;
    }
    $ids = array_column($season->get('keyholder_things')->getValue(), 'target_id');
    $context = $this->context($ids);
    foreach ($context->things as $thing) {
      // A place's parts are in the season too, and may have other approvers.
      if (array_intersect($context->lineage($thing), $ids) !== [] && in_array($id, $context->approvers($thing), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a signed-in person may see another person's name.
   *
   * Approvers see everyone, as anyone may ask them. Members see the approvers
   * and the people they take turns with.
   */
  public function seesName(UserInterface $person, AccountInterface $account): bool {
    if ($account->isAnonymous()) {
      return FALSE;
    }
    return $this->mentions('keyholder_thing', 'keyholder_approvers', $account->id())
      || $this->mentions('keyholder_thing', 'keyholder_approvers', $person->id())
      || $this->mentions('keyholder_season', 'keyholder_rotation', $person->id(), $account->id());
  }

  /**
   * Whether one node of a type names all of these people in a field.
   */
  private function mentions(string $type, string $field, int|string|null ...$people): bool {
    if (!$this->hasField($field)) {
      return FALSE;
    }
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', $type)
      ->range(0, 1);
    if ($type === 'keyholder_season') {
      // Only a published season gives anybody a turn.
      $query->condition('status', 1);
    }
    foreach ($people as $id) {
      // Each person may be a different value of the field.
      $query->condition($query->andConditionGroup()->condition($field, $id));
    }
    return (bool) $query->execute();
  }

  /**
   * The address of a booking, for the people it is sent to.
   */
  public function url(NodeInterface $booking): string {
    $url = (string) $this->configFactory->get('keyholder.settings')->get('booking_url');
    return $url === ''
      ? $booking->toUrl('canonical', ['absolute' => TRUE])->toString()
      : strtr($url, ['{uuid}' => (string) $booking->uuid(), '{id}' => (string) $booking->id()]);
  }

  /**
   * How many seconds an answer that depends on the time may be cached.
   *
   * Every time zone is some quarters of an hour from UTC, so a new hour or day
   * always starts on a quarter.
   */
  public function cacheFor(): int {
    return 900 - $this->time->getCurrentTime() % 900;
  }

  /**
   * The club-local moment now, "YYYY-MM-DDTHH:MM".
   */
  public function now(): string {
    // A demo can pin the clock, so its sample dates stay in the future.
    $frozen = $this->configFactory->get('keyholder.settings')->get('frozen_now');
    if ($frozen) {
      return $frozen;
    }
    return (new \DateTimeImmutable('@' . $this->time->getCurrentTime()))
      ->setTimezone(new \DateTimeZone($this->timezone()))
      ->format('Y-m-d\TH:i');
  }

  /**
   * The club-wide settings.
   */
  public function settings(): Settings {
    $config = $this->configFactory->get('keyholder.settings');
    return new Settings(
      waitingHoldsDates: (bool) $config->get('waiting_holds_dates'),
      onAccept: $config->get('on_accept') ?: Settings::ON_ACCEPT_DECLINE_CLASHES,
      closureReasonPublic: (bool) ($config->get('closure_reason_public') ?? TRUE),
      quotaCountsWaiting: (bool) ($config->get('quota_counts_waiting') ?? TRUE),
      seasons: $this->seasons(),
    );
  }

  /**
   * Every published season.
   *
   * @return \Drupal\keyholder\Rules\Season[]
   *   The seasons, oldest first.
   */
  private function seasons(): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'keyholder_season')
      ->condition('status', 1)
      ->sort('nid')
      ->execute();
    $seasons = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      $seasons[] = new Season(
        (string) $node->id(),
        (string) $node->label(),
        array_map(strval(...), array_column($node->get('keyholder_things')->getValue(), 'target_id')),
        (string) $node->get('keyholder_season_start')->value,
        (string) $node->get('keyholder_season_end')->value,
        $this->ruleValues($node),
        array_map(strval(...), array_column($node->get('keyholder_rotation')->getValue(), 'target_id')),
        (int) $node->get('keyholder_rotation_from')->value,
        $node->get('keyholder_open_before')->value ?: NULL,
      );
    }
    return $seasons;
  }

  /**
   * A booking member's past share of each season at the booked place.
   *
   * @return array<int, array<string, mixed>>
   *   One row for each season, newest first.
   */
  public function history(NodeInterface $booking): array {
    $ids = array_column($booking->get('keyholder_things')->getValue(), 'target_id');
    $context = $this->context($ids);
    $thing = $context->things[(string) reset($ids)] ?? NULL;
    return $thing === NULL ? [] : Rules::history((string) $booking->getOwnerId(), $thing, $context, $this->now());
  }

  /**
   * Works out what a save of a booking node means, and checks it.
   *
   * A new node is a request. A changed state is a decision: confirmed
   * accepts, declined declines, cancelled cancels. Any other change is the
   * member changing their booking.
   */
  public function evaluate(NodeInterface $node, AccountInterface $account): Outcome {
    $after = $this->toBooking($node);
    $actor = (string) $account->id();
    $is_admin = $account->hasPermission('administer bookings') || $account->hasPermission('bypass node access');
    $context = $this->context($after->things, $node->isNew() ? NULL : (string) $node->id(), TRUE);
    $now = $this->now();

    if ($node->isNew()) {
      if (!$is_admin && $after->member !== $actor && !$this->approvesAll($node, $account)) {
        return new Outcome($after, [new Violation('not_owner', 'You can only ask for a booking for yourself.')]);
      }
      return Rules::transition($after->with(['state' => Booking::WAITING]), 'submit', $actor, $is_admin, $context, $now);
    }

    $original = $this->entityTypeManager->getStorage('node')->loadUnchanged($node->id());
    $before = $this->toBooking($original);
    if (!$is_admin && $after->member !== $before->member) {
      return new Outcome($before, [new Violation('not_owner', 'A booking stays with the member it was made for.')]);
    }
    if ($after->state !== $before->state) {
      $action = [
        Booking::CONFIRMED => 'accept',
        Booking::DECLINED => 'decline',
        Booking::CANCELLED => 'cancel',
      ][$after->state] ?? NULL;
      if ($action === NULL || Rules::changed($before, $after) || $before->note !== $after->note) {
        return new Outcome($before, [new Violation('bad_state_change', 'Change the state on its own, to confirmed, declined or cancelled.')]);
      }
      return Rules::transition($before, $action, $actor, $is_admin, $context, $now, $after->reason);
    }
    return Rules::transition($before, 'change', $actor, $is_admin, $context, $now, changed: $after);
  }

  /**
   * Takes a lock for each place a booking touches, in a fixed order.
   *
   * A second booking of the same things waits, then reads storage after the
   * first has saved. A check keeps the locks for the save that follows it. The
   * save gives them back once it is kept or undone, before any mail is sent.
   *
   * A move locks the place it leaves too, so it cannot cross with a decision
   * made there.
   *
   * @param \Drupal\node\NodeInterface $booking
   *   The booking about to be checked or saved.
   *
   * @return bool
   *   FALSE when another booking held a lock for too long.
   */
  public function lock(NodeInterface $booking): bool {
    $thing_ids = array_column($booking->get('keyholder_things')->getValue(), 'target_id');
    if (!$booking->isNew()) {
      $saved = $this->entityTypeManager->getStorage('node')->loadUnchanged($booking->id());
      $thing_ids = array_merge($thing_ids, array_column($saved?->get('keyholder_things')->getValue() ?? [], 'target_id'));
    }
    $roots = [];
    foreach ($this->loadThings($thing_ids) as $thing) {
      $roots[] = $thing->get('keyholder_part_of')->target_id ?: $thing->id();
    }
    $roots = array_unique($roots);
    sort($roots);
    $names = array_map(fn (mixed $root): string => 'keyholder:' . $root, $roots);
    if ($this->database->inTransaction()) {
      $this->database->transactionManager()->addPostTransactionCallback(function () use ($names): void {
        array_map($this->lock->release(...), $names);
      });
    }
    $until = microtime(TRUE) + self::LOCK_WAIT;
    foreach ($names as $name) {
      // Several may wait for one lock, so somebody else can be first each time.
      while (!$this->lock->acquire($name, 30.0)) {
        $left = (int) ceil($until - microtime(TRUE));
        if ($left <= 0 || $this->lock->wait($name, $left)) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * Builds the context for a booking of these things.
   *
   * @param string[] $thing_ids
   *   Node ids of the things booked.
   * @param string|null $exclude
   *   A booking id to leave out, when it is the one being saved.
   * @param bool $fresh
   *   Whether to read bookings and closures again. Access checks load them
   *   before the lock is taken, and somebody else may have saved since.
   */
  public function context(array $thing_ids, ?string $exclude = NULL, bool $fresh = FALSE): Context {
    $family = $this->family($thing_ids);
    $storage = $this->entityTypeManager->getStorage('node');
    $things = array_map($this->toThing(...), $family);
    $bookings = [];
    $closures = [];
    if ($family !== []) {
      $ids = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', 'keyholder_booking')
        ->condition('keyholder_things', array_keys($family), 'IN')
        ->condition('keyholder_state', [Booking::WAITING, Booking::CONFIRMED], 'IN')
        ->execute();
      if ($fresh) {
        $storage->resetCache($ids);
      }
      foreach ($storage->loadMultiple($ids) as $node) {
        if ((string) $node->id() !== $exclude) {
          $bookings[] = $this->toBooking($node);
        }
      }
      $ids = $storage->getQuery()->accessCheck(FALSE)
        ->condition('type', 'keyholder_closure')
        ->condition('keyholder_thing', array_keys($family), 'IN')
        ->execute();
      if ($fresh) {
        $storage->resetCache($ids);
      }
      foreach ($storage->loadMultiple($ids) as $node) {
        $closures[] = new Closure(
          (string) $node->get('keyholder_thing')->target_id,
          (string) $node->get('keyholder_start')->value,
          (string) $node->get('keyholder_end')->value,
          (string) $node->get('keyholder_reason')->value,
        );
      }
    }
    return new Context($things, $bookings, $closures, $this->settings());
  }

  /**
   * The things booked, their parents, and the parents' other parts.
   *
   * @param string[] $thing_ids
   *   Node ids of the things booked.
   *
   * @return array<int|string, \Drupal\node\NodeInterface>
   *   Thing nodes keyed by node id.
   */
  public function family(array $thing_ids): array {
    $storage = $this->entityTypeManager->getStorage('node');
    $roots = [];
    foreach ($this->loadThings($thing_ids) as $thing) {
      $roots[] = $thing->get('keyholder_part_of')->target_id ?: $thing->id();
    }
    if ($roots === []) {
      return [];
    }
    $parts = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'keyholder_thing')
      ->condition('keyholder_part_of', $roots, 'IN')
      ->execute();
    return $storage->loadMultiple(array_unique(array_merge($roots, array_values($parts))));
  }

  /**
   * The open slots of a thing members may see: who booked is never in them.
   *
   * @return array<int, array{start: string, end: string, status: string, part: ?string, reason: ?string}>
   *   The slots, soonest first.
   */
  public function availability(NodeInterface $thing): array {
    $context = $this->context([(string) $thing->id()]);
    $now = $this->now();
    $mine = (string) $thing->id();
    $parent = (string) $thing->get('keyholder_part_of')->target_id;
    $slots = [];
    // Only the window members can book in: from now to the furthest start.
    $until = isset($context->things[$mine]) ? $this->lastStart($context->things[$mine], $context, $now) : '9999';
    $add = function (array $ids, string $start, string $end, string $status, ?string $reason = NULL) use (&$slots, $mine, $parent, $now, $until): void {
      if ($end <= substr($now, 0, strlen($end)) || substr($start, 0, 10) > $until) {
        return;
      }
      $slot = ['start' => $start, 'end' => $end, 'status' => $status, 'reason' => $reason];
      foreach ($ids as $id) {
        // A thing shows its own slots, its parts' slots and its parent's.
        if ($id === $mine || $id === $parent) {
          $slots[] = $slot + ['part' => NULL];
          return;
        }
      }
      foreach ($ids as $id) {
        $slots[] = $slot + ['part' => $id];
      }
    };
    foreach ($context->bookings as $booking) {
      $mine_or_parts = array_filter($booking->things, fn (string $id): bool => $id === $mine || $id === $parent || ($context->things[$id]->parent ?? NULL) === $mine);
      if ($mine_or_parts !== []) {
        $add(array_values($mine_or_parts), $booking->start, $booking->end, $booking->holds() ? 'taken' : 'waiting');
      }
    }
    foreach ($context->closures as $closure) {
      $id = $closure->thing;
      if ($id === $mine || $id === $parent || ($context->things[$id]->parent ?? NULL) === $mine) {
        $add([$id], $closure->start, $closure->end, 'closed', $context->settings->closureReasonPublic ? $closure->reason : NULL);
      }
    }
    // Clients know things by UUID, so parts are named that way.
    $uuids = array_map(fn (NodeInterface $n) => $n->uuid(), $this->loadThings(array_filter(array_column($slots, 'part'))));
    foreach ($slots as &$slot) {
      $slot['part'] = $slot['part'] === NULL ? NULL : ($uuids[$slot['part']] ?? NULL);
    }
    unset($slot);
    $order = fn (array $slot): array => [$slot['start'], (string) $slot['part']];
    usort($slots, fn (array $a, array $b): int => $order($a) <=> $order($b));
    return $this->joinSlots($slots);
  }

  /**
   * Joins slots where one starts as another ends, if they are the same kind.
   *
   * Nobody then sees where one party leaves and the next arrives. Requests
   * that overlap stay apart, as several people can wait for one date.
   *
   * @param array<int, array{start: string, end: string, status: string, part: ?string, reason: ?string}> $slots
   *   The slots, by start.
   *
   * @return array<int, array{start: string, end: string, status: string, part: ?string, reason: ?string}>
   *   The slots that are left, by start.
   */
  private function joinSlots(array $slots): array {
    $joined = [];
    $ending = [];
    foreach ($slots as $slot) {
      $kind = serialize([$slot['status'], $slot['part'], $slot['reason']]);
      $at = $ending[$kind][$slot['start']] ?? count($joined);
      unset($ending[$kind][$slot['start']]);
      $joined[$at] = ['end' => $slot['end']] + ($joined[$at] ?? $slot);
      $ending[$kind][$slot['end']] = $at;
    }
    return $joined;
  }

  /**
   * The last day a booking of a thing may start, over all its seasons.
   */
  private function lastStart(Thing $thing, Context $context, string $now): string {
    $periods = array_column(array_column($context->seasons($thing), 'rules'), 'ahead');
    $periods[] = $context->rule($thing, 'ahead');
    return max(array_map(fn (string $period): string => Time::addPeriod(Time::date($now), $period), $periods));
  }

  /**
   * Copies a booking's state and decision onto its node.
   */
  public function apply(NodeInterface $node, Booking $booking): void {
    $node->set('keyholder_state', $booking->state);
    $node->set('keyholder_asked_at', $booking->askedAt);
    $node->set('keyholder_decided_by', $booking->decidedBy);
    $node->set('keyholder_decided_at', $booking->decidedAt);
    $node->set('keyholder_reason', $booking->reason);
    // The title is made from the booking, never typed.
    $labels = array_map(fn (NodeInterface $n) => $n->label(), $this->loadThings($booking->things));
    if ($labels !== []) {
      $node->setTitle(implode(', ', $labels) . ', ' . $booking->start);
    }
  }

  /**
   * Reads a booking node.
   */
  public function toBooking(NodeInterface $node): Booking {
    return new Booking(
      $node->isNew() ? NULL : (string) $node->id(),
      array_map(fn (array $item): string => (string) $item['target_id'], $node->get('keyholder_things')->getValue()),
      (string) $node->get('keyholder_start')->value,
      (string) $node->get('keyholder_end')->value,
      (string) $node->getOwnerId(),
      (int) $node->get('keyholder_people')->value,
      $node->get('keyholder_state')->value ?: Booking::WAITING,
      (string) $node->get('keyholder_note')->value,
      $node->get('keyholder_asked_at')->value ?: NULL,
      $node->get('keyholder_decided_by')->target_id ? (string) $node->get('keyholder_decided_by')->target_id : NULL,
      $node->get('keyholder_decided_at')->value ?: NULL,
      $node->get('keyholder_reason')->value ?: NULL,
    );
  }

  /**
   * Reads a thing node. Empty fields are NULL, so the parent's value counts.
   */
  public function toThing(NodeInterface $node): Thing {
    return new Thing(...[
      'id' => (string) $node->id(),
      'label' => (string) $node->label(),
      'parent' => $node->get('keyholder_part_of')->target_id ? (string) $node->get('keyholder_part_of')->target_id : NULL,
      'approvers' => array_map(fn (array $item): string => (string) $item['target_id'], $node->get('keyholder_approvers')->getValue()),
      'bookable' => !$node->get('keyholder_booked_by_parts')->value,
    ] + $this->ruleValues($node));
  }

  /**
   * The rules a thing or season node sets, by their names on Thing.
   *
   * An empty field sets nothing, so the value comes from elsewhere.
   *
   * @return array<string, mixed>
   *   Only the rules that are set.
   */
  public function ruleValues(NodeInterface $node): array {
    $has = fn (string $field): bool => $node->hasField($field) && !$node->get($field)->isEmpty();
    $values = [];
    $map = [
      'unit' => ['keyholder_unit', 'string'],
      'sleeps' => ['keyholder_sleeps', 'int'],
      'minLength' => ['keyholder_min_length', 'int'],
      'maxLength' => ['keyholder_max_length', 'int'],
      'lengthStep' => ['keyholder_length_step', 'int'],
      'ahead' => ['keyholder_ahead', 'string'],
      'leadDays' => ['keyholder_lead_days', 'int'],
      'startTime' => ['keyholder_start_time', 'string'],
      'endTime' => ['keyholder_end_time', 'string'],
      'needsApproval' => ['keyholder_needs_approval', 'bool'],
      'allowSelfApproval' => ['keyholder_self_approval', 'bool'],
      'quotaMax' => ['keyholder_quota_max', 'int'],
      'quotaUnit' => ['keyholder_quota_unit', 'string'],
      'quotaPeriod' => ['keyholder_quota_period', 'string'],
    ];
    foreach ($map as $name => [$field, $type]) {
      if ($has($field)) {
        $value = $node->get($field)->value;
        $values[$name] = match ($type) {
          'int' => (int) $value,
          'bool' => (bool) $value,
          default => (string) $value,
        };
      }
    }
    foreach (['arrivalDays' => 'keyholder_arrival_days', 'departureDays' => 'keyholder_departure_days'] as $name => $field) {
      if ($has($field)) {
        $values[$name] = array_map(intval(...), array_column($node->get($field)->getValue(), 'value'));
      }
    }
    if ($has('keyholder_open_hours')) {
      // Office Hours counts days from 0 for Sunday, and times as HHMM.
      $clock = fn ($hhmm): string => sprintf('%02d:%02d', intdiv((int) $hhmm, 100), (int) $hhmm % 100);
      $hours = [];
      foreach ($node->get('keyholder_open_hours')->getValue() as $item) {
        $day = (int) $item['day'];
        if ($day > 6 || $item['starthours'] === NULL || $item['starthours'] === '') {
          continue;
        }
        $hours[$day === 0 ? 7 : $day][] = [$clock($item['starthours']), $clock($item['endhours'])];
      }
      $values['openHours'] = $hours;
    }
    return $values;
  }

  /**
   * Loads thing nodes by id.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The things, keyed by node id.
   */
  private function loadThings(array $ids): array {
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple(array_filter($ids));
    return array_filter($nodes, fn (NodeInterface $n): bool => $n->bundle() === 'keyholder_thing');
  }

  /**
   * Whether nodes have a field. They come from a recipe, so perhaps not yet.
   */
  private function hasField(string $name): bool {
    return $this->entityTypeManager->getStorage('field_storage_config')->load('node.' . $name) !== NULL;
  }

}
