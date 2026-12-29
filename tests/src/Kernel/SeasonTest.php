<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\keyholder\BookingStore;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that season content changes the rules of its things.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class SeasonTest extends KeyholderKernelTestBase {

  /**
   * Easter at the lodge, with some rules.
   *
   * @param array<string, mixed> $rules
   *   Field values.
   */
  private function easter(array $rules): NodeInterface {
    $season = Node::create($rules + [
      'type' => 'keyholder_season',
      'title' => 'Easter',
      'uid' => $this->approver->id(),
      'keyholder_things' => [$this->lodge->id()],
      'keyholder_season_start' => '03-01',
      'keyholder_season_end' => '05-01',
    ]);
    $season->save();
    return $season;
  }

  /**
   * Every rule field on a season is used, for the rooms of its lodge.
   */
  public function testRules(): void {
    $season = $this->easter([
      'keyholder_arrival_days' => [7],
      'keyholder_departure_days' => [7],
      'keyholder_min_length' => 7,
      'keyholder_max_length' => 14,
      'keyholder_length_step' => 7,
      'keyholder_quota_max' => 7,
    ]);
    $room = $this->rooms[0];
    // 7 March 2027 is a Sunday.
    $this->assertSame([], $this->codes($this->booking([$room], '2027-03-07', '2027-03-14')));
    $this->assertSame(['too_short', 'arrival_day', 'departure_day'], $this->codes($this->booking([$room], '2027-03-08', '2027-03-10')));
    $this->assertSame(['too_long', 'quota'], $this->codes($this->booking([$room], '2027-03-07', '2027-03-28')));
    $this->assertSame([], $this->codes($this->booking([$room], '2027-02-16', '2027-02-18')));

    // A week in one room uses up the limit for the whole lodge.
    $this->book([$room], '2027-03-07', '2027-03-14');
    $second = $this->booking([$this->rooms[1]], '2027-03-21', '2027-03-28');
    $this->assertSame(['quota'], $this->codes($second));

    $this->config('keyholder.settings')->set('quota_counts_waiting', FALSE)->save();
    $this->assertSame([], $this->codes($second));

    $season->setUnpublished()->save();
    $this->assertSame([], $this->codes($this->booking([$room], '2027-03-15', '2027-03-17')));
  }

  /**
   * An empty approval field keeps the lodge's approver.
   */
  public function testApproval(): void {
    $season = $this->easter([]);
    $this->assertSame('waiting', $this->book([$this->rooms[0]], '2027-03-07', '2027-03-09')->get('keyholder_state')->value);
    $season->set('keyholder_needs_approval', 0)->save();
    $this->assertSame('confirmed', $this->book([$this->rooms[1]], '2027-03-07', '2027-03-09')->get('keyholder_state')->value);
  }

  /**
   * Availability reaches as far as a season lets members book.
   */
  public function testAvailabilityReachesTheSeason(): void {
    $this->lodge->set('keyholder_ahead', 'P1M')->save();
    $season = $this->easter(['keyholder_ahead' => 'P6M']);
    $this->book([$this->rooms[0]], '2027-04-05', '2027-04-07');
    $starts = fn (): array => array_column($this->reload($this->rooms[0])->get('availability')->getValue(), 'start');
    $this->assertSame(['2027-04-05'], $starts());
    $season->delete();
    $this->assertSame([], $starts());
  }

  /**
   * Cached availability is dropped whenever a season changes.
   */
  public function testCacheIsDropped(): void {
    $checksum = $this->container->get('cache_tags.invalidator.checksum');
    $tag = fn (): string => (string) $checksum->getCurrentChecksum([BookingStore::CACHE_TAG]);
    $before = $tag();
    $season = $this->easter([]);
    $added = $tag();
    $season->set('keyholder_season_end', '04-15')->save();
    $changed = $tag();
    $season->delete();
    $this->assertCount(4, array_unique([$before, $added, $changed, $tag()]));
  }

}
