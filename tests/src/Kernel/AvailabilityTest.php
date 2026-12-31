<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\keyholder\BookingStore;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what everybody can see of a thing's bookings.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class AvailabilityTest extends KeyholderKernelTestBase {

  /**
   * A thing's slots, read afresh.
   *
   * @return array<int, array<string, mixed>>
   *   The slots.
   */
  private function slots(NodeInterface $thing): array {
    return $this->reload($thing)->get('availability')->getValue();
  }

  /**
   * Slots say when and why, and never who.
   */
  public function testSlots(): void {
    $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
    Node::create([
      'type' => 'keyholder_closure',
      'title' => 'New lines',
      'uid' => $this->approver->id(),
      'keyholder_thing' => $this->court->id(),
      'keyholder_start' => '2027-02-11T07:00',
      'keyholder_end' => '2027-02-11T12:00',
      'keyholder_reason' => 'New lines painted',
    ])->save();

    $this->assertEquals([
      [
        'start' => '2027-02-10T10:00',
        'end' => '2027-02-10T11:00',
        'status' => 'taken',
        'part' => NULL,
        'reason' => NULL,
      ],
      [
        'start' => '2027-02-11T07:00',
        'end' => '2027-02-11T12:00',
        'status' => 'closed',
        'part' => NULL,
        'reason' => 'New lines painted',
      ],
    ], $this->slots($this->court));
    $this->assertSame('Australia/Melbourne', $this->reload($this->court)->get('timezone')->value);

    $this->config('keyholder.settings')->set('closure_reason_public', FALSE)->save();
    $this->assertNull($this->slots($this->court)[1]['reason']);
  }

  /**
   * A cached answer ends with the hour, also where that is 45 minutes off.
   */
  public function testCacheEndsWithTheHour(): void {
    $time = $this->createStub(TimeInterface::class);
    // One minute to midnight in Kathmandu.
    $time->method('getCurrentTime')->willReturn(strtotime('2027-02-09T23:59:00+05:45'));
    $store = new BookingStore($this->container->get('entity_type.manager'), $this->container->get('config.factory'), $this->container->get('lock'), $time, $this->container->get('database'));
    $this->assertSame(60, $store->cacheFor());
    $this->assertLessThanOrEqual(900, $this->reload($this->court)->getCacheMaxAge());
  }

  /**
   * A lodge shows which room is wanted. The other room stays free.
   */
  public function testParts(): void {
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');

    $slot = ['start' => '2027-02-12', 'end' => '2027-02-14', 'status' => 'waiting', 'reason' => NULL];
    $this->assertEquals([$slot + ['part' => $this->rooms[0]->uuid()]], $this->slots($this->lodge));
    $this->assertEquals([$slot + ['part' => NULL]], $this->slots($this->rooms[0]));
    $this->assertSame([], $this->slots($this->rooms[1]));

    $this->decide($booking, 'confirmed', $this->approver);
    $this->assertSame('taken', $this->slots($this->rooms[0])[0]['status']);
  }

  /**
   * Stays that touch are one stretch, in each room and in the whole place.
   */
  public function testTouchingSlots(): void {
    $this->config('keyholder.settings')->set('on_accept', 'leave')->save();
    $stays = [
      [0, '2027-02-12', '2027-02-14', 'confirmed'],
      [0, '2027-02-14', '2027-02-17', 'confirmed'],
      [1, '2027-02-14', '2027-02-16', 'confirmed'],
      // A night apart, so nothing joins these to the others.
      [0, '2027-02-18', '2027-02-20', 'waiting'],
      [0, '2027-02-19', '2027-02-21', 'waiting'],
      [0, '2027-02-20', '2027-02-22', 'waiting'],
    ];
    foreach ($stays as $n => [$room, $start, $end, $state]) {
      $stay = $this->book([$this->rooms[$room]], $start, $end, $n % 2 ? $this->other : $this->member);
      if ($state === 'confirmed') {
        $this->decide($stay, $state, $this->approver);
      }
    }
    $list = fn (NodeInterface $thing): array => array_map(
      fn (array $slot): array => [$slot['start'], $slot['end'], $slot['status'], $slot['part']],
      $this->slots($thing),
    );
    $one = $this->rooms[0]->uuid();
    $two = $this->rooms[1]->uuid();
    $this->assertSame([
      ['2027-02-12', '2027-02-17', 'taken', $one],
      ['2027-02-14', '2027-02-16', 'taken', $two],
      ['2027-02-18', '2027-02-22', 'waiting', $one],
      ['2027-02-19', '2027-02-21', 'waiting', $one],
    ], $list($this->lodge));
    $this->assertSame([
      ['2027-02-12', '2027-02-17', 'taken', NULL],
      ['2027-02-18', '2027-02-22', 'waiting', NULL],
      ['2027-02-19', '2027-02-21', 'waiting', NULL],
    ], $list($this->rooms[0]));
  }

  /**
   * Past slots are left out.
   */
  public function testPastSlots(): void {
    $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
    $this->config('keyholder.settings')->set('frozen_now', '2027-02-10T11:00')->save();
    $this->assertSame([], $this->slots($this->court));
  }

  /**
   * A cached thing is dropped when a booking changes, and within the hour.
   */
  public function testCaching(): void {
    $court = $this->reload($this->court);
    $this->assertContains(BookingStore::CACHE_TAG, $court->getCacheTags());
    $this->assertGreaterThan(0, $court->getCacheMaxAge());
    $this->assertLessThanOrEqual(3600, $court->getCacheMaxAge());

    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $before = $checksum->getCurrentChecksum([BookingStore::CACHE_TAG]);
    $booking = $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
    $after = $checksum->getCurrentChecksum([BookingStore::CACHE_TAG]);
    $this->assertGreaterThan($before, $after);
    $booking->delete();
    $this->assertSame([], $this->slots($this->court));
  }

}
