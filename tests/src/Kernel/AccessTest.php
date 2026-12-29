<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\user\Entity\Role;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;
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
