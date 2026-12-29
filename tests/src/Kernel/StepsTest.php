<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Session\AccountInterface;
use Drupal\keyholder\Steps;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the steps for arriving and leaving.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class StepsTest extends KeyholderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->lodge
      ->set('keyholder_arrival_steps', [['text' => 'Turn on the gas. The code is 1234.', 'important' => FALSE]])
      ->set('keyholder_departure_steps', [
        ['text' => 'Turn off the gas', 'important' => TRUE],
        ['text' => 'Empty the fridge', 'important' => FALSE],
      ])
      ->save();
    $this->rooms[1]->set('keyholder_departure_steps', [['text' => 'Close the window', 'important' => FALSE]])->save();
  }

  /**
   * A confirmed booking of rooms for the member, whatever the dates.
   *
   * @param \Drupal\node\NodeInterface[] $rooms
   *   The rooms.
   * @param string $start
   *   When it starts.
   * @param string $end
   *   When it ends.
   */
  private function stay(array $rooms, string $start, string $end): NodeInterface {
    $booking = $this->booking($rooms, $start, $end)->set('keyholder_state', 'confirmed')->setSyncing(TRUE);
    $booking->save();
    return $this->reload($booking);
  }

  /**
   * Moves the clock.
   */
  private function at(string $now): void {
    $this->config('keyholder.settings')->set('frozen_now', $now)->save();
  }

  /**
   * What a booking's steps say, by their keys.
   *
   * @return array<string, string>
   *   The text of each step.
   */
  private function steps(NodeInterface $booking): array {
    return array_column($booking->get('steps')->getValue(), 'text', 'step');
  }

  /**
   * Sets which steps are ticked, as somebody, and saves.
   *
   * @param \Drupal\node\NodeInterface $booking
   *   The booking.
   * @param string[] $texts
   *   What the ticked steps say.
   * @param \Drupal\Core\Session\AccountInterface|null $as
   *   Who ticks them. The member unless told otherwise.
   */
  private function tick(NodeInterface $booking, array $texts, ?AccountInterface $as = NULL): NodeInterface {
    $this->setCurrentUser($as ?? $this->member);
    $booking = $this->reload($booking);
    $keys = array_keys(array_intersect($this->steps($booking), $texts));
    $booking->set('keyholder_ticks', array_map(fn (string $key): array => ['step' => $key], $keys));
    $this->assertSame([], $this->codes($booking));
    $booking->save();
    return $this->reload($booking);
  }

  /**
   * The codes for a set of ticks that is refused.
   *
   * @return array<int, string|null>
   *   The violation codes.
   */
  private function refused(NodeInterface $booking, string $key, array $values = []): array {
    $booking = $this->reload($booking);
    $booking->set('keyholder_ticks', [['step' => $key]]);
    foreach ($values as $name => $value) {
      $booking->set($name, $value);
    }
    return $this->codes($booking);
  }

  /**
   * A room uses its own list, then the lodge's, and shared steps show once.
   */
  public function testListsComeFromTheParent(): void {
    $this->assertSame(
      ['Turn on the gas. The code is 1234.', 'Turn off the gas', 'Empty the fridge'],
      array_values($this->steps($this->stay([$this->rooms[0]], '2027-02-12', '2027-02-14'))),
    );
    $this->assertSame(
      ['Turn on the gas. The code is 1234.', 'Turn off the gas', 'Empty the fridge', 'Close the window'],
      array_values($this->steps($this->stay($this->rooms, '2027-02-12', '2027-02-14'))),
    );
    $this->assertSame([], $this->steps($this->stay([$this->court], '2027-02-12T09:00', '2027-02-12T10:00')));
  }

  /**
   * A guest sees the steps only near a confirmed booking.
   */
  public function testWhoSeesTheSteps(): void {
    $booking = $this->stay([$this->rooms[0]], '2027-02-16', '2027-02-18');
    $sees = fn (AccountInterface $account, string $field = 'steps'): bool => $this->reload($booking)->get($field)->access('view', $account);
    $visitor = User::getAnonymousUser();

    $days = [
      '2027-02-08T23:59' => FALSE,
      '2027-02-09T00:00' => TRUE,
      '2027-02-25T23:59' => TRUE,
      '2027-02-26T00:00' => FALSE,
    ];
    foreach ($days as $now => $expected) {
      $this->at($now);
      foreach (['steps', 'keyholder_ticks'] as $field) {
        $this->assertSame($expected, $sees($this->member, $field), $now);
        $this->assertTrue($sees($this->approver, $field));
        $this->assertFalse($sees($this->other, $field));
        $this->assertFalse($sees($visitor, $field));
      }
    }

    // The number of days can be changed.
    $this->at('2027-02-15T12:00');
    $this->config('keyholder.settings')->set('steps_days', 0)->save();
    $this->assertFalse($sees($this->member));
    $this->at('2027-02-16T12:00');
    $this->assertTrue($sees($this->member));

    // A cache may keep the answer for this person only, and not for long.
    $access = $this->reload($booking)->get('steps')->access('view', $this->member, TRUE);
    $this->assertInstanceOf(CacheableDependencyInterface::class, $access);
    $this->assertContains('user', $access->getCacheContexts());
    $this->assertLessThanOrEqual(900, $access->getCacheMaxAge());
    $this->assertGreaterThan(0, $access->getCacheMaxAge());

    // A cancelled booking takes the steps with it.
    $this->reload($booking)->set('keyholder_state', 'cancelled')->setSyncing(TRUE)->save();
    $this->assertFalse($sees($this->member));
    $this->assertTrue($sees($this->approver));
  }

  /**
   * A thing's lists are for its approvers and the people who edit it.
   */
  public function testWhoSeesTheLists(): void {
    $editor = $this->person('marek', ['access content', 'edit any keyholder_thing content']);
    $admin = $this->person('dev', ['access content', 'administer bookings']);
    foreach (['keyholder_arrival_steps', 'keyholder_departure_steps'] as $field) {
      foreach ([$this->approver, $editor, $admin] as $account) {
        $this->assertTrue($this->lodge->get($field)->access('view', $account), $account->getAccountName());
      }
      foreach ([$this->member, User::getAnonymousUser()] as $account) {
        $this->assertFalse($this->lodge->get($field)->access('view', $account), $account->getAccountName());
      }
    }
    // A room is approved by the lodge's approver.
    $this->assertTrue($this->rooms[1]->get('keyholder_departure_steps')->access('view', $this->approver));
  }

  /**
   * Ticks record who and when, and leave the booking alone.
   */
  public function testTicks(): void {
    // The guest has left, so the booking itself cannot change.
    $booking = $this->stay([$this->rooms[0]], '2027-02-05', '2027-02-08');
    $booking = $this->tick($booking, ['Turn off the gas']);
    $first = $booking->get('keyholder_ticks')->getValue();
    $this->assertCount(1, $first);
    $this->assertSame('Turn off the gas', $first[0]['text']);
    $this->assertSame($this->member->uuid(), $first[0]['by']);
    $this->assertSame('2027-02-09T09:40', $first[0]['at']);
    $this->assertSame('confirmed', $booking->get('keyholder_state')->value);
    $this->assertSame([], $this->sentMails());

    // An earlier tick keeps its time when another is added.
    $this->at('2027-02-09T11:00');
    $booking = $this->tick($booking, ['Turn off the gas', 'Empty the fridge']);
    $this->assertSame(['2027-02-09T09:40', '2027-02-09T11:00'], array_column($booking->get('keyholder_ticks')->getValue(), 'at'));
    $booking = $this->tick($booking, ['Turn off the gas']);
    $this->assertSame($first, $booking->get('keyholder_ticks')->getValue());

    // Nobody can rewrite a tick by sending it again.
    $forged = ['by' => $this->other->uuid(), 'at' => '2020-01-01T00:00', 'text' => 'x'] + $first[0];
    $booking->setSyncing(FALSE)->set('keyholder_ticks', [$forged]);
    $this->container->get(Steps::class)->stamp($booking, $this->member);
    $this->assertSame($first, $booking->get('keyholder_ticks')->getValue());

    // A tick stays on record when the list changes.
    $this->lodge->set('keyholder_departure_steps', [['text' => 'Turn off the gas and the power', 'important' => TRUE]])->save();
    $booking = $this->tick($booking, ['Turn off the gas and the power']);
    $this->assertSame(['Turn off the gas', 'Turn off the gas and the power'], array_column($booking->get('keyholder_ticks')->getValue(), 'text'));
  }

  /**
   * Ticks are refused for the wrong person, time, step or booking.
   */
  public function testRefusedTicks(): void {
    $booking = $this->stay([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $key = array_keys($this->steps($booking))[0];
    $this->assertSame([], $this->refused($booking, $key));
    $this->assertSame(['unknown_step'], $this->refused($booking, 'nothing'));
    $this->assertSame(['steps_alone'], $this->refused($booking, $key, ['keyholder_people' => 1]));
    $this->setCurrentUser($this->approver);
    $this->assertSame(['not_owner'], $this->refused($booking, $key));
    $this->setCurrentUser($this->member);

    $later = $this->stay([$this->rooms[0]], '2027-02-20', '2027-02-22');
    $this->assertSame(['steps_closed'], $this->refused($later, $key));

    // A new request has nothing to tick.
    $request = $this->booking([$this->rooms[0]], '2027-02-16', '2027-02-18')->set('keyholder_ticks', [['step' => $key]]);
    $this->assertSame(['steps_alone'], $this->codes($request));
    $this->expectException(EntityStorageException::class);
    $request->save();
  }

  /**
   * A guest is reminded once, after leaving an important step undone.
   */
  public function testReminder(): void {
    $left = $this->stay([$this->rooms[0]], '2027-02-10', '2027-02-12');
    $tidy = $this->stay([$this->rooms[1]], '2027-02-10', '2027-02-12');
    $this->stay([$this->rooms[0]], '2027-01-10', '2027-01-12');
    $cron = function (string $now): array {
      $this->at($now);
      $this->container->get('module_handler')->invoke('keyholder', 'cron');
      return $this->sentMails();
    };
    // They leave at 10 am on the last day.
    $this->assertSame([], $cron('2027-02-12T09:59'));
    $this->assertSame(['imogen@example.com: Steps left to do: Wombat'], $cron('2027-02-12T10:00'));
    $this->assertStringNotContainsString('gas', (string) $this->getMails()[0]['body']);
    $this->assertSame([], $cron('2027-02-12T13:00'));

    // Showing the steps for longer, much later, does not send it again.
    $this->config('keyholder.settings')->set('steps_days', 30)->save();
    $this->container->get('keyvalue.expirable')->get('keyholder.reminded')->deleteAll();
    $this->assertSame([], $cron('2027-02-13T09:00'));
    $this->config('keyholder.settings')->set('steps_days', 7)->save();
    $reminded = $this->container->get('keyvalue')->get('keyholder.reminded');
    $this->assertCount(1, $reminded->getAll());
    $left->delete();
    $this->assertSame([], $reminded->getAll());

    // Unfinished steps that are not important are left alone.
    $this->assertSame(['Close the window'], array_slice(array_values($this->steps($tidy)), -1));

    // A finished list needs no reminder.
    $done = $this->tick($this->stay([$this->rooms[0]], '2027-02-13', '2027-02-14'), ['Turn off the gas']);
    $this->assertCount(1, $done->get('keyholder_ticks'));
    $this->assertSame([], $cron('2027-02-14T12:00'));
  }

}
