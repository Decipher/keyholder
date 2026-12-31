<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\keyholder\Rules\Time;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests people who act at the same moment.
 *
 * Each pair of requests is sent together. One pair could miss a fault by luck,
 * so there are several.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class SameMomentTest extends JsonApiTestBase {

  /**
   * The days to try. The hall and the court are free on all of them.
   */
  private const array DAYS = ['2027-02-17', '2027-02-19', '2027-02-22', '2027-02-23'];

  /**
   * Two clashing requests cannot both be accepted, or both be booked.
   */
  public function testOnlyOneWins(): void {
    foreach (self::DAYS as $day) {
      $this->checkApprovals($day);
      $this->checkBookings($day);
    }
  }

  /**
   * People who want different rooms of one place all get an answer.
   */
  public function testDifferentRooms(): void {
    $rooms = ['imogen' => 'Wombat', 'rosa' => 'Wagtail', 'callum' => 'Bogong'];
    foreach (['2027-05-03', '2027-05-10', '2027-05-17', '2027-05-24'] as $day) {
      $end = Time::addDays($day, 2);
      $this->assertAllBook($rooms, $day, $end);

      // The same, straight after an approver cancels a stay there.
      $from = Time::addDays($day, 3);
      $end = Time::addDays($day, 5);
      [, $document] = $this->ask('imogen', 'Wombat', $from, $end);
      $id = $document['data']['id'];
      $this->assertSame(200, $this->patch($id, 'petra', ['keyholder_state' => 'confirmed'])[0]);
      $cancel = ['keyholder_state' => 'cancelled', 'keyholder_reason' => 'The roof leaks.'];
      $this->assertSame(200, $this->patch($id, 'petra', $cancel)[0]);
      $this->assertAllBook(['rosa' => 'Wombat', 'callum' => 'Wagtail'], $from, $end);
    }
  }

  /**
   * Checks that people who ask for a room at once all succeed.
   */
  private function assertAllBook(array $rooms, string $start, string $end): void {
    $requests = [];
    foreach ($rooms as $name => $room) {
      $requests[] = $this->start('POST', 'node/keyholder_booking', $name, $this->request($room, $start, $end));
    }
    $codes = [];
    foreach (Utils::unwrap($requests) as $response) {
      [$status, $document] = $this->answer($response);
      $codes[] = trim($status . ' ' . implode(' ', array_column($document['errors'] ?? [], 'code')));
    }
    $this->assertSame(array_fill(0, count($rooms), '201'), $codes, $start);
  }

  /**
   * An approver accepts two clashing requests at once.
   */
  private function checkApprovals(string $day): void {
    $ids = [];
    foreach (['rosa', 'callum'] as $name) {
      [$status, $document] = $this->ask($name, 'Club hall', $day . 'T10:00', $day . 'T12:00');
      $this->assertSame([201, 'waiting'], [$status, $document['data']['attributes']['keyholder_state'] ?? NULL], $day);
      $ids[] = $document['data']['id'];
    }
    $accept = function (string $id): PromiseInterface {
      $data = $this->change($id, ['keyholder_state' => 'confirmed']);
      return $this->start('PATCH', 'node/keyholder_booking/' . $id, 'petra', $data);
    };
    $this->assertOneWins(array_map($accept, $ids), 200, 'given_to_another', $day);

    $states = [];
    foreach ($ids as $id) {
      [, $document] = $this->call('GET', 'node/keyholder_booking/' . $id, 'petra');
      $states[] = $document['data']['attributes']['keyholder_state'];
    }
    $this->assertEqualsCanonicalizing(['confirmed', 'declined'], $states, $day);
  }

  /**
   * Two members book the same hour of the court at once.
   */
  private function checkBookings(string $day): void {
    $data = $this->request('Tennis court', $day . 'T12:00', $day . 'T13:00');
    $book = fn (string $name): PromiseInterface => $this->start('POST', 'node/keyholder_booking', $name, $data);
    $this->assertOneWins(array_map($book, ['rosa', 'callum']), 201, 'taken', $day);
  }

  /**
   * Checks that one request succeeds, and the other is told why not.
   *
   * @param \GuzzleHttp\Promise\PromiseInterface[] $requests
   *   Two requests that are under way.
   * @param int $success
   *   The status of the one that wins.
   * @param string $code
   *   The error code of the one that loses.
   * @param string $day
   *   The day, for the message.
   */
  private function assertOneWins(array $requests, int $success, string $code, string $day): void {
    $answers = array_map($this->answer(...), Utils::unwrap($requests));
    // A failure shows what each was told.
    $told = $day;
    foreach ($answers as [$status, $document]) {
      $told .= ', ' . $status . ' ' . implode(' ', array_column($document['errors'] ?? [], 'code'));
    }
    $this->assertEqualsCanonicalizing([$success, 422], array_column($answers, 0), $told);
    foreach ($answers as [$status, $document]) {
      if ($status === 422) {
        $this->assertSame([$code], array_column($document['errors'], 'code'), $day);
      }
    }
  }

}
