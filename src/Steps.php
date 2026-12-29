<?php

declare(strict_types=1);

namespace Drupal\keyholder;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\keyholder\Rules\Booking;
use Drupal\keyholder\Rules\Outcome;
use Drupal\keyholder\Rules\Time;
use Drupal\keyholder\Rules\Violation;
use Drupal\node\NodeInterface;

/**
 * The steps for arriving and leaving, and what a guest has ticked off.
 */
final readonly class Steps {

  /**
   * Fields that may hold a key code, so few people see them.
   */
  public const array PRIVATE_FIELDS = [
    'steps',
    'keyholder_ticks',
    'keyholder_arrival_steps',
    'keyholder_departure_steps',
  ];

  /**
   * The fields on a thing, by the stage they are for.
   */
  private const array STAGES = [
    'arrival' => 'keyholder_arrival_steps',
    'departure' => 'keyholder_departure_steps',
  ];

  /**
   * Where the bookings whose guests were reminded are kept. */
  private const string REMINDED = 'keyholder.reminded';

  public function __construct(
    private BookingStore $store,
    private BookingMailer $mailer,
    private EntityTypeManagerInterface $entityTypeManager,
    private ConfigFactoryInterface $configFactory,
    private KeyValueFactoryInterface $keyValue,
  ) {}

  /**
   * The steps of a booking: each thing's own, or its parent's.
   *
   * @return array<string, array{step: string, stage: string, thing: string, text: string, important: bool}>
   *   The steps by key. The key changes when the text does.
   */
  public function forBooking(NodeInterface $booking): array {
    $steps = [];
    foreach (self::STAGES as $stage => $field) {
      foreach ($booking->get('keyholder_things')->referencedEntities() as $thing) {
        $parent = $thing->get('keyholder_part_of')->target_id;
        $from = $thing->get($field)->isEmpty() && $parent ? $this->entityTypeManager->getStorage('node')->load($parent) : $thing;
        if (!$from instanceof NodeInterface) {
          continue;
        }
        foreach ($from->get($field)->getValue() as $item) {
          $key = substr(hash('sha256', implode('|', [$stage, $from->uuid(), $item['text']])), 0, 16);
          $steps[$key] = [
            'step' => $key,
            'stage' => $stage,
            'thing' => (string) $from->uuid(),
            'text' => (string) $item['text'],
            'important' => (bool) $item['important'],
          ];
        }
      }
    }
    return $steps;
  }

  /**
   * Whether an account may see a booking's steps and ticks.
   *
   * A guest sees them while they need them. Approvers always do.
   */
  public function seesBooking(NodeInterface $booking, AccountInterface $account): bool {
    return $account->hasPermission('administer bookings')
      || $this->store->approvesAll($booking, $account)
      || ($this->isOwner($booking, $account) && $this->isOpen($booking));
  }

  /**
   * Whether an account may see the steps a thing has.
   */
  public function seesThing(NodeInterface $thing, AccountInterface $account): bool {
    return $account->hasPermission('administer bookings')
      || $this->store->approves($thing, $account)
      || $thing->access('update', $account);
  }

  /**
   * Checks a save that ticks steps, which has rules of its own.
   *
   * A guest ticks steps during and after their booking, when the booking
   * itself can no longer be changed.
   *
   * @return \Drupal\keyholder\Rules\Outcome|null
   *   The outcome, or NULL when no tick was added or taken away.
   */
  public function evaluate(NodeInterface $booking, AccountInterface $account): ?Outcome {
    $original = $this->original($booking);
    $sent = array_keys($this->ticks($booking));
    $had = $original instanceof NodeInterface ? array_keys($this->ticks($original)) : [];
    if (!array_diff($sent, $had) && !array_diff($had, $sent)) {
      return NULL;
    }
    $after = $this->store->toBooking($booking);
    $before = $original instanceof NodeInterface ? $this->store->toBooking($original) : $after;
    $refuse = fn (string $code, string $message): Outcome => new Outcome($before, [new Violation($code, $message)]);
    if (!$original instanceof NodeInterface || $before != $after) {
      return $refuse('steps_alone', 'Tick steps on their own, not with another change.');
    }
    if (!$account->hasPermission('administer bookings') && !$this->isOwner($original, $account)) {
      return $refuse('not_owner', 'Only the member can tick off their steps.');
    }
    if (!$this->isOpen($original)) {
      return $refuse('steps_closed', 'These steps cannot be ticked off now.');
    }
    if (array_diff($sent, $had, array_keys($this->forBooking($original)))) {
      return $refuse('unknown_step', 'That step is not on the list any more.');
    }
    return new Outcome($before);
  }

  /**
   * Records who ticked each step and when, whatever the client sent.
   */
  public function stamp(NodeInterface $booking, AccountInterface $account): void {
    $original = $this->original($booking);
    $had = $original instanceof NodeInterface ? $this->ticks($original) : [];
    $sent = array_keys($this->ticks($booking));
    $steps = $this->forBooking($booking);
    // A tick stays when its step is no longer on the thing.
    $ticks = array_diff_key($had, $steps);
    foreach ($sent as $key) {
      $ticks[$key] = $had[$key] ?? [
        'step' => $key,
        'text' => $steps[$key]['text'] ?? '',
        'by' => $this->entityTypeManager->getStorage('user')->load($account->id())?->uuid(),
        'at' => $this->store->now(),
      ];
    }
    $booking->set('keyholder_ticks', array_values($ticks));
  }

  /**
   * Reminds guests who left with an important step not ticked off, once.
   */
  public function remind(): void {
    $now = $this->store->now();
    $ids = $this->entityTypeManager->getStorage('node')->getQuery()->accessCheck(FALSE)
      ->condition('type', 'keyholder_booking')
      ->condition('keyholder_state', Booking::CONFIRMED)
      ->condition('keyholder_end', Time::addDays(Time::date($now), -$this->days()), '>=')
      ->condition('keyholder_end', $now, '<')
      ->execute();
    $reminded = $this->keyValue->get(self::REMINDED);
    foreach ($this->entityTypeManager->getStorage('node')->loadMultiple($ids) as $node) {
      if ($reminded->has((string) $node->id())) {
        continue;
      }
      $left = array_diff_key($this->forBooking($node), $this->ticks($node));
      $left = array_filter($left, fn (array $step): bool => $step['stage'] === 'departure' && $step['important']);
      $booking = $this->store->toBooking($node);
      if ($left !== [] && $this->store->endMoment($booking) <= $now) {
        $reminded->set((string) $node->id(), $now);
        $this->mailer->queue([['to' => 'member', 'template' => 'steps_left', 'booking' => $booking]]);
      }
    }
  }

  /**
   * Forgets that a deleted booking's guest was reminded.
   */
  public function forget(NodeInterface $node): void {
    $this->keyValue->get(self::REMINDED)->delete((string) $node->id());
  }

  /**
   * Whether a booking is confirmed, and near enough to need its steps.
   */
  private function isOpen(NodeInterface $node): bool {
    $booking = $this->store->toBooking($node);
    $today = Time::date($this->store->now());
    return $booking->holds()
      && Time::addDays(Time::date($booking->start), -$this->days()) <= $today
      && $today <= Time::addDays(Time::date($booking->end), $this->days());
  }

  /**
   * Whether a booking is for this account.
   */
  private function isOwner(NodeInterface $booking, AccountInterface $account): bool {
    return $account->isAuthenticated() && (string) $booking->getOwnerId() === (string) $account->id();
  }

  /**
   * How many days before and after a booking its guest sees the steps.
   */
  private function days(): int {
    return (int) ($this->configFactory->get('keyholder.settings')->get('steps_days') ?? 7);
  }

  /**
   * The booking as it was last saved.
   */
  private function original(NodeInterface $booking): ?NodeInterface {
    $original = $booking->isNew() ? NULL : $this->entityTypeManager->getStorage('node')->loadUnchanged($booking->id());
    return $original instanceof NodeInterface ? $original : NULL;
  }

  /**
   * A booking's ticks, by the key of their step.
   *
   * @return array<int|string, array<string, mixed>>
   *   The ticks.
   */
  private function ticks(NodeInterface $booking): array {
    return array_column($booking->get('keyholder_ticks')->getValue(), NULL, 'step');
  }

}
