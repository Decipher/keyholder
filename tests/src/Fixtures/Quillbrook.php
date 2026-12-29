<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Fixtures;

use Drupal\keyholder\Rules\Booking;
use Drupal\keyholder\Rules\Closure;
use Drupal\keyholder\Rules\Season;
use Drupal\keyholder\Rules\Thing;

/**
 * The made-up Quillbrook Community Club, as the designs show it.
 *
 * Every screen shows Tuesday 9 February 2027 at 9:40 am. The places, people
 * and bookings are invented. Member and thing ids are short machine names
 * here. The demo recipe holds the same club as content.
 */
final class Quillbrook {

  public const string NOW = '2027-02-09T09:40';

  public const string ME = 'imogen';

  public const string APPROVER = 'petra';

  /**
   * The members, by id.
   *
   * @return array<string, string>
   *   Names by id.
   */
  public static function members(): array {
    return [
      'imogen' => 'Imogen T.',
      'petra' => 'Petra V.',
      'rosa' => 'Rosa K.',
      'callum' => 'Callum W.',
      'tobias' => 'Tobias M.',
      'priya' => 'Priya N.',
      'dev' => 'Dev O.',
      'leilani' => 'Leilani B.',
      'marek' => 'Marek S.',
      'jonas' => 'Jonas P.',
      'farah' => 'Farah D.',
      'elke' => 'Elke R.',
      'neil' => 'Neil B.',
      'odette' => 'Odette C.',
      'nadia' => 'Nadia F.',
      'sami' => 'Sami W.',
      'greta' => 'Greta L.',
      'hugo' => 'Hugo P.',
    ];
  }

  /**
   * The things to book, with descriptions for the content.
   *
   * @return array<string, array{thing: Thing, description: string, beds?: string}>
   *   The things by id.
   */
  public static function things(): array {
    $every_day = fn (string $open, string $close): array => array_fill_keys(range(1, 7), [$open, $close]);
    $rooms = [
      'wombat' => ['Wombat', '1 double bed', 2],
      'wagtail' => ['Wagtail', '2 single beds', 2],
      'bogong' => ['Bogong', '1 double, 1 bunk', 4],
      'currawong' => ['Currawong', '1 double bed', 2],
      'possum' => ['Possum', '2 bunks', 4],
      'echidna' => ['Echidna', '1 double, 1 single', 3],
      'lyrebird' => ['Lyrebird', '1 double bed', 2],
      'magpie' => ['Magpie', '3 single beds', 3],
      'quoll' => ['Quoll', '1 bunk', 2],
    ];

    $things = [
      'court' => [
        'thing' => new Thing('court', 'Tennis court', unit: 'hour', sleeps: 4, minLength: 1, maxLength: 2, ahead: 'P14D', openHours: $every_day('07:00', '21:00'), needsApproval: FALSE),
        'description' => 'One hard court with lights, beside the hall. Rackets are in the shed.',
      ],
      'hall' => [
        'thing' => new Thing('hall', 'Club hall', unit: 'hour', sleeps: 80, minLength: 1, maxLength: 6, ahead: 'P6M', openHours: $every_day('08:00', '22:00'), needsApproval: TRUE, approvers: [self::APPROVER]),
        'description' => 'The main hall, with a kitchen and stacking chairs for 80.',
      ],
      'kayaks' => [
        'thing' => new Thing('kayaks', 'Two kayaks', unit: 'day', sleeps: 2, minLength: 1, maxLength: 3, ahead: 'P1M', startTime: '08:00', endTime: '18:00', needsApproval: FALSE),
        'description' => 'A pair of sit-on kayaks with paddles and vests. Collect from 8 am, back by 6 pm.',
      ],
      'trailer' => [
        'thing' => new Thing('trailer', 'Box trailer', unit: 'day', sleeps: 1, minLength: 1, maxLength: 2, ahead: 'P1M', startTime: '08:00', endTime: '18:00', needsApproval: FALSE),
        'description' => 'A caged box trailer with a seven-pin plug.',
      ],
      'cabin' => [
        'thing' => new Thing('cabin', 'River cabin', unit: 'night', sleeps: 6, minLength: 2, maxLength: 7, ahead: 'P6M', startTime: '14:00', endTime: '10:00', needsApproval: TRUE, approvers: [self::APPROVER]),
        'description' => 'Three small bedrooms, a wood stove and a deck over the water, 20 minutes up the river road.',
      ],
      'lodge' => [
        'thing' => new Thing('lodge', 'Brumblegap Lodge', unit: 'night', sleeps: 24, minLength: 2, maxLength: 10, ahead: 'P6M', startTime: '14:00', endTime: '10:00', needsApproval: TRUE, approvers: [self::APPROVER], bookable: FALSE),
        'description' => 'Nine rooms under one roof at Brumblegap, for walkers in summer and skiers in winter. Members share the kitchen, the fire and the drying room.',
      ],
    ];
    foreach ($rooms as $id => [$label, $beds, $sleeps]) {
      $things[$id] = [
        'thing' => new Thing($id, $label, parent: 'lodge', sleeps: $sleeps),
        'description' => '',
        'beds' => $beds,
      ];
    }
    return $things;
  }

  /**
   * The things alone, as the rules take them.
   *
   * @return \Drupal\keyholder\Rules\Thing[]
   *   The things.
   */
  public static function thingList(): array {
    return array_values(array_map(fn (array $t) => $t['thing'], self::things()));
  }

  /**
   * The seasons.
   *
   * @return \Drupal\keyholder\Rules\Season[]
   *   The seasons.
   */
  public static function seasons(): array {
    return [
      new Season('easter', 'Easter at the lodge', ['lodge'], '03-20', '04-17', [
        'arrivalDays' => [7],
        'departureDays' => [7],
        'minLength' => 7,
        'lengthStep' => 7,
        'quotaMax' => 7,
        'quotaPeriod' => 'season',
      ]),
      // Three families take turns. It opens to everyone in September.
      new Season('christmas', 'Christmas at the lodge', ['lodge'], '12-20', '01-05', [], ['odette', 'neil', 'farah'], 2025, 'P3M'),
    ];
  }

  /**
   * The closures.
   *
   * @return \Drupal\keyholder\Rules\Closure[]
   *   The closures.
   */
  public static function closures(): array {
    return [
      new Closure('court', self::at(11, 7), self::at(11, 12), 'New lines painted'),
      new Closure('trailer', self::day(12), self::day(13), 'New tyres'),
      new Closure('cabin', self::day(22), self::day(25), 'Roof repairs'),
      new Closure('quoll', self::day(15), self::day(20), 'Broken window'),
    ];
  }

  /**
   * The bookings and requests.
   *
   * @return \Drupal\keyholder\Rules\Booking[]
   *   The bookings.
   */
  public static function bookings(): array {
    $ok = Booking::CONFIRMED;
    $wait = Booking::WAITING;
    $rows = [];

    $hours = [
      'court' => [
        [8, 8, 9, 'rosa', $ok],
        [8, 17, 19, 'callum', $ok],
        [9, 7, 8, 'tobias', $ok],
        [9, 18, 20, 'priya', $ok],
        [10, 9, 11, 'rosa', $ok],
        [10, 17, 18, 'dev', $ok],
        [11, 18, 19, 'imogen', $ok],
        [12, 16, 18, 'leilani', $ok],
        [13, 8, 10, 'callum', $ok],
        [13, 10, 12, 'priya', $ok],
        [13, 15, 16, 'rosa', $ok],
        [14, 9, 11, 'marek', $ok],
        [14, 16, 17, 'jonas', $ok],
        [15, 17, 19, 'callum', $ok],
      ],
      'hall' => [
        [3, 18, 20, 'imogen', $ok],
        [8, 18, 20, 'priya', $ok],
        [9, 10, 12, 'rosa', $ok],
        [9, 19, 21, 'callum', $ok],
        [10, 18, 20, 'tobias', $ok],
        [11, 9, 12, 'leilani', $ok],
        [12, 19, 22, 'marek', $ok],
        [13, 15, 18, 'dev', $wait],
        [14, 9, 12, 'jonas', $ok],
        [15, 18, 20, 'priya', $ok],
        [20, 14, 18, 'imogen', $wait],
      ],
    ];
    foreach ($hours as $thing => $list) {
      foreach ($list as [$d, $from, $to, $who, $state]) {
        $rows[] = [[$thing], self::at($d, $from), self::at($d, $to), $who, $state, 2];
      }
    }

    // First and last day, the last inclusive here and stored as the day after.
    $days = [
      'kayaks' => [
        [6, 6, 'imogen', $ok],
        [8, 8, 'tobias', $ok],
        [13, 13, 'leilani', $ok],
        [14, 14, 'imogen', $ok],
      ],
      'trailer' => [[9, 10, 'marek', $ok], [14, 14, 'callum', $ok]],
    ];
    foreach ($days as $thing => $list) {
      foreach ($list as [$first, $last, $who, $state]) {
        $rows[] = [[$thing], self::day($first), self::day($last + 1), $who, $state, 1];
      }
    }

    $nights = [
      [['cabin'], 5, 8, 'rosa', $ok, 4],
      [['cabin'], 10, 12, 'tobias', $ok, 2],
      [['cabin'], 12, 14, 'leilani', $ok, 5],
      [['cabin'], 19, 22, 'marek', $wait, 5],
      [['cabin'], 20, 22, 'jonas', $wait, 4],
      [['wombat', 'wagtail'], 5, 9, 'farah', $ok, 4],
      [['magpie'], 8, 11, 'elke', $ok, 3],
      [['bogong', 'echidna'], 10, 14, 'neil', $ok, 6],
      [['wombat', 'currawong', 'possum'], 12, 15, 'odette', $ok, 7],
      [['lyrebird'], 13, 16, 'nadia', $ok, 2],
      [['bogong'], 14, 17, 'sami', $ok, 4],
      [['possum'], 15, 20, 'greta', $ok, 4],
      [['wombat'], 17, 20, 'hugo', $ok, 2],
      [['currawong'], 18, 21, 'elke', $ok, 2],
      [['lyrebird', 'magpie'], 19, 21, 'priya', $wait, 5],
      [['wombat', 'possum'], 22, 25, 'imogen', $wait, 6],
    ];
    foreach ($nights as [$things, $arrive, $leave, $who, $state, $people]) {
      $rows[] = [$things, self::day($arrive), self::day($leave), $who, $state, $people];
    }

    // The last two turns at the lodge for Christmas.
    $rows[] = [['bogong'], '2025-12-22', '2025-12-29', 'odette', $ok, 4];
    $rows[] = [['wombat', 'wagtail'], '2026-12-21', '2026-12-28', 'neil', $ok, 4];

    $bookings = [];
    foreach ($rows as $i => [$things, $start, $end, $who, $state, $people]) {
      $bookings[] = new Booking('b' . ($i + 1), $things, $start, $end, $who, $people, $state, askedAt: '2027-02-01T09:00');
    }
    return $bookings;
  }

  /**
   * A date in February 2027.
   */
  public static function day(int $day): string {
    return sprintf('2027-02-%02d', $day);
  }

  /**
   * A whole hour on a day in February 2027.
   */
  public static function at(int $day, int $hour): string {
    return sprintf('2027-02-%02dT%02d:00', $day, $hour);
  }

}
