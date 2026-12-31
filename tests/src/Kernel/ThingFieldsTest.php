<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that times and periods typed as text are checked when saved.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class ThingFieldsTest extends KeyholderKernelTestBase {

  /**
   * Only what the rules can read is accepted.
   *
   * @param string $type
   *   The content type.
   * @param array<string, bool> $values
   *   Whether each value is accepted, by "field value".
   */
  #[DataProvider('dataProviderTypedValues')]
  public function testTypedValues(string $type, array $values): void {
    foreach ($values as $typed => $accepted) {
      [$field, $value] = explode(' ', $typed, 2);
      $node = Node::create(['type' => $type, 'title' => 'Test', $field => $value]);
      $this->assertSame($accepted, $this->isAccepted($node, $field), $typed);
    }
  }

  /**
   * Values for testTypedValues().
   */
  public static function dataProviderTypedValues(): \Iterator {
    yield 'a thing' => [
      'bookable',
      [
        'field_ahead P14D' => TRUE,
        'field_ahead P6M' => TRUE,
        'field_ahead P1Y6M' => TRUE,
        'field_ahead 2 weeks' => FALSE,
        'field_ahead P' => FALSE,
        'field_start_time 14:00' => TRUE,
        'field_start_time 2pm' => FALSE,
        'field_end_time 24:00' => FALSE,
      ],
    ];
    yield 'a closure' => [
      'closure',
      [
        'field_start 2027-03-01' => TRUE,
        'field_start 2027-03-01T09:00' => TRUE,
        'field_start 1 March' => FALSE,
        'field_end 2027-3-1' => FALSE,
      ],
    ];
    yield 'a season' => [
      'season',
      [
        'field_season_start 12-20' => TRUE,
        'field_season_end 20-12' => FALSE,
        'field_season_end 2-1' => FALSE,
        'field_season_start 02-31' => FALSE,
        'field_season_start 04-31' => FALSE,
        'field_season_start 02-28' => TRUE,
        // Most years have no 29 February.
        'field_season_end 02-29' => FALSE,
        'field_max_length -1' => FALSE,
        'field_quota_max 0' => FALSE,
        'field_quota_max 1' => TRUE,
        'field_ahead 1 year' => FALSE,
        'field_open_before P2M' => TRUE,
        'field_open_before 2 months' => FALSE,
      ],
    ];
  }

  /**
   * A closure has to end after it starts, or it would close nothing.
   *
   * @param string $start
   *   When it starts.
   * @param string $end
   *   When it ends.
   * @param string[] $codes
   *   The rules it breaks.
   */
  #[DataProvider('dataProviderClosureOrder')]
  public function testClosureOrder(string $start, string $end, array $codes): void {
    $closure = Node::create([
      'type' => 'closure',
      'title' => 'Painting',
      'uid' => $this->approver->id(),
      'field_thing' => $this->court->id(),
      'field_start' => $start,
      'field_end' => $end,
      'field_reason' => 'Painting',
    ]);
    $this->assertSame($codes, $this->codes($closure));
  }

  /**
   * Starts and ends for testClosureOrder().
   */
  public static function dataProviderClosureOrder(): \Iterator {
    yield 'one day' => ['2027-03-01', '2027-03-02', []];
    yield 'one hour' => ['2027-03-01T09:00', '2027-03-01T10:00', []];
    yield 'the same day' => ['2027-03-01', '2027-03-01', ['end_before_start']];
    yield 'the same midnight' => ['2027-03-01', '2027-03-01T00:00', ['end_before_start']];
    yield 'a day and a morning' => ['2027-03-01', '2027-03-01T09:00', []];
    yield 'back to front' => ['2027-03-02', '2027-03-01', ['end_before_start']];
    yield 'the same moment' => ['2027-03-01T09:00', '2027-03-01T09:00', ['end_before_start']];
  }

  /**
   * Whether a field's value passes validation.
   */
  private function isAccepted(NodeInterface $node, string $field): bool {
    return $node->get($field)->validate()->count() === 0;
  }

}
