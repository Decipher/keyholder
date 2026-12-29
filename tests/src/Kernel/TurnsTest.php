<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\keyholder\BookingStore;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests turns at a season, and who sees them and a member's history.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class TurnsTest extends KeyholderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['basic_auth'];

  /**
   * Easter at the lodge. It is the other member's turn in 2027.
   */
  private NodeInterface $easter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container = $this->container->get('kernel')->rebuildContainer();
    $this->container->get('router.builder')->rebuild();
    Role::load(AccountInterface::ANONYMOUS_ROLE)?->grantPermission('access content')->save();
    foreach ([$this->member, $this->other, $this->approver] as $user) {
      $user->setPassword('quillbrook')->save();
    }
    $this->easter = Node::create([
      'type' => 'keyholder_season',
      'title' => 'Easter',
      'uid' => $this->approver->id(),
      'keyholder_things' => [$this->lodge->id()],
      'keyholder_season_start' => '03-01',
      'keyholder_season_end' => '05-01',
      'keyholder_rotation' => [$this->member->id(), $this->other->id()],
      'keyholder_rotation_from' => 2026,
      'keyholder_open_before' => 'P2W',
    ]);
    $this->easter->save();
    $this->setCurrentUser($this->member);
  }

  /**
   * What somebody reads of a node's fields over JSON:API.
   *
   * @return array<string, mixed>
   *   Attributes and relationships, by name.
   */
  private function read(NodeInterface $node, ?UserInterface $as): array {
    $login = $as instanceof UserInterface ? ['PHP_AUTH_USER' => $as->getAccountName(), 'PHP_AUTH_PW' => 'quillbrook'] : [];
    $uri = '/jsonapi/node/' . $node->bundle() . '/' . $node->uuid();
    $request = Request::create($uri, 'GET', [], [], [], $login + ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    // Each real request loads its nodes afresh.
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode());
    $data = json_decode((string) $response->getContent(), TRUE)['data'];
    return $data['attributes'] + ($data['relationships'] ?? []);
  }

  /**
   * The season is kept for one member, then opens to everyone.
   */
  public function testTurn(): void {
    $request = $this->booking([$this->rooms[0]], '2027-03-07', '2027-03-09');
    $this->assertSame(['not_your_turn'], $this->codes($request));
    $this->setCurrentUser($this->other);
    $this->assertSame([], $this->codes($this->booking([$this->rooms[0]], '2027-03-07', '2027-03-09', $this->other)));
    $this->setCurrentUser($this->member);

    $this->config('keyholder.settings')->set('frozen_now', '2027-02-15T09:00')->save();
    $this->assertSame([], $this->codes($request));
  }

  /**
   * Only approvers read a member's history, whoever reads the booking first.
   */
  public function testHistoryIsForApprovers(): void {
    // Requests for last year cannot be made, so save one as the site would.
    $past = $this->booking([$this->rooms[1]], '2026-03-06', '2026-03-10')->set('keyholder_state', 'confirmed')->setSyncing(TRUE);
    $past->save();
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');

    $history = $this->read($booking, $this->approver)['member_history'];
    $this->assertSame(['season' => 'Easter', 'from' => '2026-03-01', 'units' => 4, 'bookings' => 1, 'turn' => TRUE], $history[0]);
    $this->assertArrayNotHasKey('member_history', $this->read($booking, $this->member));
    $this->assertArrayHasKey('member_history', $this->read($booking, $this->approver));

    // A cache may keep it for this person only, until a booking changes.
    $access = $booking->get('member_history')->access('view', $this->approver, TRUE);
    $this->assertInstanceOf(CacheableDependencyInterface::class, $access);
    $this->assertContains('user', $access->getCacheContexts());
    $this->assertContains(BookingStore::CACHE_TAG, $access->getCacheTags());
    // A season joins the list on its first day.
    $this->assertGreaterThan(0, $access->getCacheMaxAge());
    $this->assertLessThanOrEqual(900, $access->getCacheMaxAge());

    // The history follows the bookings it counts.
    $past->delete();
    $this->assertSame(0, $this->read($booking, $this->approver)['member_history'][0]['bookings']);
  }

  /**
   * Whose turn it is shows only to those who take turns, and approvers.
   */
  public function testTurnsArePrivate(): void {
    $outsider = $this->person('dev', ['access content']);
    $outsider->setPassword('quillbrook')->save();
    // The season is for the lodge, so it is for this approver's room too.
    $warden = $this->person('marek', ['access content']);
    $warden->setPassword('quillbrook')->save();
    $this->rooms[0]->set('keyholder_approvers', [$warden->id()])->save();
    foreach ([$this->approver, $warden, $this->member, $this->other] as $user) {
      $this->assertArrayHasKey('keyholder_rotation', $this->read($this->easter, $user));
    }
    foreach ([$outsider, NULL] as $user) {
      $fields = $this->read($this->easter, $user);
      $this->assertArrayNotHasKey('keyholder_rotation', $fields);
      $this->assertArrayNotHasKey('keyholder_rotation_from', $fields);
      $this->assertSame('P2W', $fields['keyholder_open_before']);
    }

    // A season for one room is not for the approver of another.
    $this->easter->set('keyholder_things', [$this->rooms[1]->id()])->save();
    $this->assertArrayNotHasKey('keyholder_rotation', $this->read($this->easter, $warden));
  }

}
