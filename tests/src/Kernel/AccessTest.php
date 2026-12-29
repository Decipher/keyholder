<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\user\Entity\Role;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\keyholder\Hook\BookingHooks;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that only the member and the approvers can read a booking.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class AccessTest extends KeyholderKernelTestBase {

  /**
   * A booking of a room, waiting for approval.
   */
  private NodeInterface $booking;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    Role::load(AccountInterface::ANONYMOUS_ROLE)?->grantPermission('access content')->save();
    $this->booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
  }

  /**
   * How many bookings a person's own query finds.
   */
  private function finds(AccountInterface $account): int {
    $this->setCurrentUser($account);
    return count($this->container->get('entity_type.manager')->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'keyholder_booking')
      ->execute());
  }

  /**
   * The member and the approver can read it. Nobody else can.
   */
  public function testWhoCanRead(): void {
    $visitor = new AnonymousUserSession();
    $this->assertTrue($this->booking->access('view', $this->member));
    $this->assertTrue($this->booking->access('view', $this->approver));
    $this->assertTrue($this->booking->access('update', $this->approver));
    $this->assertFalse($this->booking->access('view', $this->other));
    $this->assertFalse($this->booking->access('view', $visitor));
    $this->assertFalse($this->booking->access('delete', $this->member));

    $this->assertSame(1, $this->finds($this->member));
    $this->assertSame(1, $this->finds($this->approver));
    $this->assertSame(0, $this->finds($this->other));
    $this->assertSame(0, $this->finds($visitor));

    // Things themselves are public.
    $this->assertTrue($this->court->access('view', $visitor));
  }

  /**
   * Bookings stay private when node access records are out of date.
   */
  public function testStaleRecordsDoNotOpenBookings(): void {
    $this->container->get('database')->insert('node_access')->fields([
      'nid' => 0,
      'langcode' => '',
      'fallback' => 1,
      'gid' => 0,
      'realm' => 'all',
      'grant_view' => 1,
      'grant_update' => 0,
      'grant_delete' => 0,
    ])->execute();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();

    $visitor = new AnonymousUserSession();
    $this->assertSame(1, $this->finds($visitor), 'The record opens every node to queries.');
    $this->assertFalse($this->booking->access('view', $visitor));
    $this->assertFalse($this->booking->access('view', $this->other));
  }

  /**
   * What the rules decide cannot be typed in.
   */
  public function testFieldsTheRulesSet(): void {
    foreach (['keyholder_asked_at', 'keyholder_decided_by', 'keyholder_decided_at'] as $name) {
      $this->assertFalse($this->booking->get($name)->access('edit', $this->approver), $name);
    }
    $this->assertFalse($this->booking->get('uid')->access('edit', $this->member));
    $this->assertFalse($this->booking->get('keyholder_reason')->access('edit', $this->member));
    $this->assertTrue($this->booking->get('keyholder_reason')->access('edit', $this->approver));

    // An approver may book for a member, but not move the booking later.
    $new = $this->booking([$this->rooms[1]], '2027-02-12', '2027-02-14');
    $this->assertTrue($new->get('uid')->access('edit', $this->approver));
    $this->assertFalse($new->get('uid')->access('edit', $this->other));
    $this->assertFalse($this->booking->get('uid')->access('edit', $this->approver));
  }

  /**
   * Names of members are not public, and members see only a few of them.
   */
  public function testWhoSeesNames(): void {
    $neil = $this->person('neil', ['access content']);
    $sees = fn (UserInterface $person, AccountInterface $account): bool => $person->access('view label', $account);

    $visitor = new AnonymousUserSession();
    $this->assertFalse($sees($this->member, $visitor));
    $this->assertFalse($sees($this->approver, $visitor));
    $this->assertFalse($sees($this->other, $this->member));
    $this->assertFalse($sees($this->member, $this->other));

    // Everyone sees themselves, and who decides about their bookings.
    $this->assertTrue($sees($this->member, $this->member));
    $this->assertTrue($sees($this->approver, $this->member));
    // An approver sees anyone who may ask.
    $this->assertTrue($sees($this->member, $this->approver));
    $this->assertTrue($sees($this->other, $this->approver));

    // People who take turns see each other, once the season is published.
    $season = Node::create([
      'type' => 'keyholder_season',
      'title' => 'Christmas',
      'status' => 0,
      'keyholder_things' => [$this->lodge->id()],
      'keyholder_season_start' => '12-20',
      'keyholder_season_end' => '01-10',
      'keyholder_rotation' => [$this->member->id(), $this->other->id()],
      'keyholder_rotation_from' => 2026,
    ]);
    $season->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('user')->resetCache();
    $this->assertFalse($sees($this->other, $this->member));
    $season->setPublished()->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('user')->resetCache();
    $this->assertTrue($sees($this->other, $this->member));
    $this->assertFalse($sees($neil, $this->member));
    $this->assertFalse($sees($this->member, $neil));

    // Permissions that already open names still do.
    $this->assertTrue($sees($this->member, $this->person('ada', ['administer bookings'])));
    $this->assertTrue($sees($this->member, $this->person('greta', ['access user profiles'])));
  }

  /**
   * Whoever can read every name can also filter by name.
   */
  public function testWhoFiltersByName(): void {
    $name = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('user')['name'];
    $hooks = $this->container->get(BookingHooks::class);
    $this->assertInstanceOf(BookingHooks::class, $hooks);
    $refused = fn (AccountInterface $account): bool => $hooks->filterAccess($name, $account)->isForbidden();
    $this->assertTrue($refused(new AnonymousUserSession()));
    $this->assertTrue($refused($this->member));
    foreach (['administer users', 'access user profiles', 'administer bookings'] as $permission) {
      $this->assertFalse($refused($this->person(strtr($permission, ' ', '_'), [$permission])), $permission);
    }
  }

  /**
   * A person with the permission can do all of it.
   */
  public function testAdministrator(): void {
    $admin = $this->person('ada', ['access content', 'administer bookings']);
    $this->assertTrue($this->booking->get('uid')->access('edit', $admin));
    $this->assertSame(1, $this->finds($admin));
    $this->assertTrue($this->booking->access('view', $admin));
    $this->assertTrue($this->booking->access('update', $admin));
    $this->assertFalse($this->booking->access('delete', $admin));
    $booking = $this->decide($this->booking, 'confirmed', $admin);
    $this->assertSame('confirmed', $booking->get('keyholder_state')->value);
  }

  /**
   * A new approver finds the bookings made before, and the old one does not.
   */
  public function testChangeOfApprover(): void {
    $this->lodge->set('keyholder_approvers', [$this->other->id()])->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertSame(1, $this->finds($this->other));
    $this->assertTrue($this->booking->access('update', $this->other));
    $this->assertSame(0, $this->finds($this->approver));
    $this->assertFalse($this->booking->access('view', $this->approver));

    // A room with its own approver is not the lodge approver's to see.
    $this->rooms[0]->set('keyholder_approvers', [$this->approver->id()])->save();
    $this->assertSame(0, $this->finds($this->other));
    $this->assertSame(1, $this->finds($this->approver));
  }

}
