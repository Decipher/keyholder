<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what each person can read and change over JSON:API.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class JsonApiTest extends JsonApiTestBase {

  /**
   * Visitors, members and approvers each get what is theirs, and no more.
   */
  public function testWhoCanDoWhat(): void {
    $this->checkVisitor();
    $this->checkMember();
    $this->checkApprover();
    $this->checkFilters();
    $this->checkSteps();
  }

  /**
   * A visitor sees when things are free, and never who booked them.
   */
  private function checkVisitor(): void {
    $booking = $this->bookingOf('rosa');
    // Bookings cannot be found by asking about them in another way.
    $queries = [
      [200, []],
      [200, ['include' => 'uid']],
      [200, ['filter' => ['field_state' => 'confirmed']]],
      [401, ['sort' => 'uid.name']],
      [401, ['filter' => ['uid.name' => 'rosa']]],
    ];
    foreach ($queries as [$expected, $query]) {
      [$status, $document] = $this->call('GET', 'node/booking', query: $query);
      $this->assertSame([$expected, $expected === 200 ? [] : NULL], [$status, $document['data'] ?? NULL], Json::encode($query));
      $this->assertArrayNotHasKey('included', $document);
    }
    foreach (['', '/uid', '/relationships/uid', '/field_things'] as $rest) {
      [$status, $document] = $this->call('GET', 'node/booking/' . $booking . $rest);
      $this->assertContains($status, [401, 403, 404], $rest);
      $this->assertStringNotContainsString('rosa', Json::encode($document));
    }
    [$status, $document] = $this->call('GET', 'user/user');
    $this->assertSame(200, $status);
    $this->assertStringNotContainsString('rosa', Json::encode($document));

    [, $document] = $this->call('GET', 'node/bookable/' . $this->node('bookable', 'Tennis court')->uuid());
    $slots = $document['data']['attributes']['availability'];
    $this->assertGreaterThan(5, count($slots));
    foreach ($slots as $slot) {
      $this->assertEqualsCanonicalizing(['start', 'end', 'status', 'part', 'reason'], array_keys($slot));
    }

    [$status] = $this->call('POST', 'node/booking', NULL, ['type' => 'node--booking', 'attributes' => ['title' => 'x']]);
    $this->assertContains($status, [401, 403]);
  }

  /**
   * A member books for themselves, within the rules.
   */
  private function checkMember(): void {
    [, $document] = $this->call('GET', 'node/booking', 'imogen', query: ['include' => 'uid']);
    $this->assertNotEmpty($document['data']);
    $this->assertSame([$this->user('imogen')->uuid()], $this->owners($document));
    [$status] = $this->call('GET', 'node/booking/' . $this->bookingOf('rosa'), 'imogen');
    $this->assertSame(403, $status);

    [$status, $document] = $this->ask('imogen', 'Tennis court', '2027-02-10T12:00', '2027-02-10T13:00');
    $this->assertSame(201, $status);
    $this->assertSame('confirmed', $document['data']['attributes']['field_state']);
    $mine = $document['data']['id'];

    // Rosa has the court at 9 am, whether Imogen asks or moves there.
    [$status, $document] = $this->ask('imogen', 'Tennis court', '2027-02-10T09:00', '2027-02-10T10:00');
    $this->assertSame([422, ['taken']], [$status, array_column($document['errors'], 'code')]);
    $this->assertStringNotContainsString('rosa', Json::encode($document));
    [$status, $document] = $this->patch($mine, 'imogen', [
      'field_start' => '2027-02-10T09:00',
      'field_end' => '2027-02-10T10:00',
    ]);
    $this->assertSame([422, ['taken']], [$status, array_column($document['errors'], 'code')]);

    [$status, $document] = $this->patch($mine, 'imogen', ['field_people' => 4]);
    $this->assertSame([200, 4], [$status, $document['data']['attributes']['field_people']]);

    // What the rules decide cannot be sent, on a new booking or an old one.
    foreach (['field_asked_at', 'field_decided_at', 'field_reason'] as $field) {
      [$status] = $this->ask('imogen', 'Tennis court', '2027-02-10T13:00', '2027-02-10T14:00', [$field => '2020-01-01T00:00']);
      $this->assertSame(403, $status, $field);
      [$status] = $this->patch($mine, 'imogen', [$field => '2020-01-01T00:00']);
      $this->assertSame(403, $status, $field);
    }

    // Nobody books in somebody else's name, or hands a booking over.
    [$status] = $this->ask('imogen', 'Tennis court', '2027-02-10T13:00', '2027-02-10T14:00', for: 'rosa');
    $this->assertSame(403, $status);
    $data = $this->change($mine, []);
    $data['relationships']['uid'] = $this->owner('rosa');
    [$status] = $this->call('PATCH', 'node/booking/' . $mine, 'imogen', $data);
    $this->assertContains($status, [403, 422]);

    [$status, $document] = $this->ask('imogen', 'Club hall', '2027-02-16T10:00', '2027-02-16T12:00');
    $this->assertSame([201, 'waiting'], [$status, $document['data']['attributes']['field_state']]);
    $request = $document['data']['id'];
    [$status] = $this->patch($request, 'imogen', ['field_state' => 'confirmed']);
    $this->assertSame(422, $status);

    // A decision cannot also rewrite the member's note.
    [$status] = $this->patch($request, 'imogen', ['field_note' => 'For the choir']);
    $this->assertSame(200, $status);
    [$status] = $this->patch($request, 'petra', [
      'field_state' => 'confirmed',
      'field_note' => 'Not what they wrote',
    ]);
    $this->assertSame(422, $status);
    [, $document] = $this->call('GET', 'node/booking/' . $request, 'imogen');
    $this->assertSame('waiting', $document['data']['attributes']['field_state']);
    $this->assertSame('For the choir', $document['data']['attributes']['field_note']);
  }

  /**
   * An approver decides about their own things only.
   */
  private function checkApprover(): void {
    $query = ['include' => 'field_things,uid', 'page' => ['limit' => 50]];
    [, $document] = $this->call('GET', 'node/booking', 'petra', query: $query);
    $titles = array_map(fn (array $item): string => $item['attributes']['title'] ?? $item['attributes']['display_name'], $document['included']);
    $this->assertContains('Marek S.', $titles);
    $this->assertContains('Club hall', $titles);
    $this->assertNotContains('Tennis court', $titles);

    [$status, $document] = $this->ask('petra', 'Club hall', '2027-02-18T10:00', '2027-02-18T12:00', for: 'rosa');
    $this->assertSame(201, $status);
    $this->assertSame($this->user('rosa')->uuid(), $document['data']['relationships']['uid']['data']['id']);
    [$status] = $this->ask('petra', 'Tennis court', '2027-02-10T14:00', '2027-02-10T15:00', for: 'rosa');
    $this->assertSame(403, $status);

    $court = $this->bookingOf('rosa');
    [$status] = $this->patch($court, 'petra', ['field_state' => 'cancelled', 'field_reason' => 'x']);
    $this->assertSame(403, $status);
  }

  /**
   * Nobody learns a private value by filtering or sorting on it.
   */
  private function checkFilters(): void {
    $private = [
      ['node/season', ['filter' => ['field_rotation_from' => '1999']]],
      ['node/season', ['sort' => 'field_rotation_from']],
      ['node/season', ['filter' => ['field_rotation.name' => 'rosa']]],
      ['node/season', ['filter' => ['field_rotation.id' => $this->user('rosa')->uuid()]]],
      ['node/bookable', ['filter' => ['field_approvers.name' => 'petra']]],
      ['user/user', ['filter' => ['name' => 'petra']]],
      ['user/user', ['filter' => ['field_display_name' => 'Petra V.']]],
      ['node/bookable', ['filter' => ['field_approvers.field_display_name' => 'Petra V.']]],
      ['node/bookable', ['filter' => ['field_arrival_steps.text' => ['operator' => 'CONTAINS', 'value' => '24']]]],
    ];
    foreach ($private as [$path, $query]) {
      foreach ([NULL, 'imogen'] as $name) {
        [$status, $document] = $this->call('GET', $path, $name, query: $query);
        $this->assertContains($status, [401, 403], $path . ' ' . Json::encode($query) . ' as ' . $name);
        $this->assertArrayNotHasKey('data', $document);
      }
    }
    // Everything else can still be filtered.
    [$status, $document] = $this->call('GET', 'node/bookable', query: ['filter' => ['field_unit' => 'hour']]);
    $this->assertSame(200, $status);
    $this->assertNotEmpty($document['data']);
  }

  /**
   * A guest reads and ticks the steps, and nobody else can find the code.
   */
  private function checkSteps(): void {
    $court = 'node/bookable/' . $this->node('bookable', 'Tennis court')->uuid();
    foreach ([NULL, 'rosa', 'imogen'] as $name) {
      [, $document] = $this->call('GET', $court, $name);
      $this->assertStringNotContainsString('2468', Json::encode($document));
    }
    $mine = $this->bookingOf('imogen');
    [, $document] = $this->call('GET', 'node/booking/' . $mine, 'imogen');
    $steps = $document['data']['attributes']['steps'];
    $this->assertCount(5, $steps);
    $this->assertSame('arrival', $steps[0]['stage']);
    $this->assertSame('Unlock the gate. The code is 2468.', $steps[0]['text']);
    $this->assertFalse($steps[0]['important']);
    $this->assertSame([], $document['data']['attributes']['field_ticks']);

    // Only the key counts. Who and when come from the site.
    $forged = [
      'step' => $steps[0]['step'],
      'text' => 'x',
      'by' => 'somebody else',
      'at' => '2020-01-01T00:00',
    ];
    [$status, $document] = $this->patch($mine, 'imogen', ['field_ticks' => [$forged]]);
    $this->assertSame(200, $status);
    $this->assertSame([
      [
        'step' => $steps[0]['step'],
        'text' => $steps[0]['text'],
        'by' => $this->user('imogen')->uuid(),
        'at' => '2027-02-09T09:40',
      ],
    ], $document['data']['attributes']['field_ticks']);
    [$status] = $this->patch($mine, 'rosa', ['field_ticks' => []]);
    $this->assertSame(403, $status);
  }

  /**
   * The court booking of a member, which has no approver.
   */
  private function bookingOf(string $name): string {
    $bookings = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties([
      'type' => 'booking',
      'uid' => $this->user($name)->id(),
      'field_things' => $this->node('bookable', 'Tennis court')->id(),
    ]);
    $booking = reset($bookings);
    $this->assertInstanceOf(NodeInterface::class, $booking);
    return (string) $booking->uuid();
  }

  /**
   * Who owns the bookings in a list.
   *
   * @return string[]
   *   The UUID of each owner, once.
   */
  private function owners(array $document): array {
    $owner = fn (array $booking): string => $booking['relationships']['uid']['data']['id'];
    return array_values(array_unique(array_map($owner, $document['data'])));
  }

}
