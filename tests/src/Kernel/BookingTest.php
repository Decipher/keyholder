<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\node\Entity\Node;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Tests saving bookings, and the mails that follow.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class BookingTest extends KeyholderKernelTestBase {

  /**
   * A thing that needs no approval is booked at once.
   */
  public function testBookedAtOnce(): void {
    $booking = $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');

    $this->assertSame('confirmed', $booking->get('keyholder_state')->value);
    $this->assertSame('2027-02-09T09:40', $booking->get('keyholder_asked_at')->value);
    $this->assertSame('Court, 2027-02-10T10:00', $booking->label());
    $this->assertSame(['imogen@example.com: Booked: Court'], $this->sentMails());
  }

  /**
   * Changing a confirmed booking tells the member it changed.
   */
  public function testChangeMail(): void {
    $booking = $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
    $this->sentMails();

    $booking->set('keyholder_start', '2027-02-10T14:00')->set('keyholder_end', '2027-02-10T15:00')->save();
    $this->assertSame(['imogen@example.com: Changed: Court'], $this->sentMails());
    $this->assertStringContainsString('2027-02-10T14:00 to 2027-02-10T15:00', $this->getMails()[0]['body']);

    // Nothing that matters to the booking changed.
    $this->reload($booking)->save();
    $this->assertSame([], $this->sentMails());
  }

  /**
   * Accepting a request declines the one it clashes with, and tells both.
   */
  public function testApprovalDeclinesTheClash(): void {
    $mine = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $theirs = $this->book([$this->rooms[0]], '2027-02-13', '2027-02-15', $this->other);
    $this->assertSame('waiting', $mine->get('keyholder_state')->value);
    $this->assertSame(['petra@example.com: A request for Wombat', 'petra@example.com: A request for Wombat'], $this->sentMails());

    $mine = $this->decide($mine, 'confirmed', $this->approver);
    $this->assertSame('confirmed', $mine->get('keyholder_state')->value);
    $this->assertSame($this->approver->id(), $mine->get('keyholder_decided_by')->target_id);
    $theirs = $this->reload($theirs);
    $this->assertSame('declined', $theirs->get('keyholder_state')->value);
    $this->assertSame('Someone else was given these dates.', $theirs->get('keyholder_reason')->value);
    $this->assertSame(['imogen@example.com: Booked: Wombat', 'rosa@example.com: Not this time: Wombat'], $this->sentMails());
  }

  /**
   * Each broken rule is a violation with its own code.
   */
  public function testValidationCodes(): void {
    $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00', $this->other);
    Node::create([
      'type' => 'keyholder_closure',
      'title' => 'New lines',
      'uid' => $this->approver->id(),
      'keyholder_thing' => $this->court->id(),
      'keyholder_start' => '2027-02-11T07:00',
      'keyholder_end' => '2027-02-11T12:00',
      'keyholder_reason' => 'New lines painted',
    ])->save();
    $this->setCurrentUser($this->member);

    $this->assertSame([], $this->codes($this->booking([$this->court], '2027-02-10T11:00', '2027-02-10T12:00')));
    $this->assertSame(['taken'], $this->codes($this->booking([$this->court], '2027-02-10T10:00', '2027-02-10T12:00')));
    $this->assertSame(['too_long'], $this->codes($this->booking([$this->court], '2027-02-10T12:00', '2027-02-10T15:00')));
    $this->assertSame(['closed'], $this->codes($this->booking([$this->court], '2027-02-11T08:00', '2027-02-11T09:00')));
    $this->assertSame(['not_bookable'], $this->codes($this->booking([$this->lodge], '2027-02-12', '2027-02-14')));
    $this->assertSame(['not_owner'], $this->codes($this->booking([$this->court], '2027-02-12T08:00', '2027-02-12T09:00', $this->other)));
  }

  /**
   * Code that saves without validating is still held to the rules.
   */
  public function testSavingWithoutValidatingIsRefused(): void {
    $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00', $this->other);

    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('Taken from 2027-02-10T10:00 to 2027-02-10T11:00.');
    $this->book([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
  }

  /**
   * Somebody else booking the same thing at that moment gives a clear answer.
   */
  public function testBusy(): void {
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturn(FALSE);
    $lock->method('wait')->willReturn(TRUE);
    $this->container->set('lock', $lock);
    $this->container->set('keyholder.store', NULL);

    $this->assertSame(['busy'], $this->codes($this->booking([$this->court], '2027-02-10T10:00', '2027-02-10T11:00')));
  }

  /**
   * A member cannot approve, and an approver has to say why they decline.
   */
  public function testWhoMayDecide(): void {
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');

    $booking->set('keyholder_state', 'confirmed');
    $this->assertSame(['not_approver'], $this->codes($booking));

    $this->setCurrentUser($this->approver);
    $booking->set('keyholder_state', 'declined');
    $this->assertSame(['reason_required'], $this->codes($booking));
    $booking->set('keyholder_reason', 'Working bee that weekend');
    $this->assertSame([], $this->codes($booking));

    // The field refuses a state it does not list, and so do the rules.
    $booking->set('keyholder_state', 'nonsense');
    $this->assertContains('bad_state_change', $this->codes($booking));
  }

  /**
   * A member can cancel, and the approver hears about it.
   */
  public function testMemberCancels(): void {
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $this->sentMails();

    $booking = $this->decide($booking, 'cancelled', $this->member);
    $this->assertSame('cancelled', $booking->get('keyholder_state')->value);
    $this->assertSame(['petra@example.com: A member cancelled: Wombat'], $this->sentMails());
  }

  /**
   * Moving an approved booking sends it back to the approver.
   */
  public function testChangeWaitsAgain(): void {
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $booking = $this->decide($booking, 'confirmed', $this->approver);

    $this->setCurrentUser($this->member);
    $booking->set('keyholder_end', '2027-02-15')->save();
    $booking = $this->reload($booking);
    $this->assertSame('waiting', $booking->get('keyholder_state')->value);
    $this->assertTrue($booking->get('keyholder_decided_by')->isEmpty());

    $booking->setOwnerId((int) $this->other->id());
    $this->assertSame(['not_owner'], $this->codes($booking));
  }

  /**
   * Imported content is saved as it is.
   */
  public function testSyncingSkipsTheRules(): void {
    $booking = $this->booking([$this->court], '2020-01-01T10:00', '2020-01-01T11:00');
    $booking->set('keyholder_state', 'confirmed');
    $booking->setSyncing(TRUE);
    $this->assertSame([], $this->codes($booking));
    $booking->save();
    $this->assertSame('2020-01-01T10:00', $this->reload($booking)->get('keyholder_start')->value);
    $this->assertSame([], $this->sentMails());
  }

  /**
   * A decision cannot also rewrite the member's note.
   */
  public function testDecisionKeepsTheNote(): void {
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $this->setCurrentUser($this->approver);
    $booking->set('keyholder_state', 'confirmed')->set('keyholder_note', 'Not what they wrote');
    $this->assertSame(['bad_state_change'], $this->codes($booking));
  }

  /**
   * A decision sees what another request saved since this one began.
   */
  public function testDecisionReadsAgainUnderTheLock(): void {
    $this->config('keyholder.settings')->set('on_accept', 'leave')->save();
    $mine = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $theirs = $this->book([$this->rooms[0]], '2027-02-13', '2027-02-15', $this->other);
    // The access check loads both bookings before the lock.
    $this->assertTrue($mine->access('update', $this->approver));
    // Another request then confirms theirs, unseen by this one.
    $this->container->get('database')->update('node__keyholder_state')
      ->fields(['keyholder_state_value' => 'confirmed'])
      ->condition('entity_id', $theirs->id())
      ->execute();
    $this->setCurrentUser($this->approver);
    $mine->set('keyholder_state', 'confirmed');
    $this->assertSame(['overtaken'], $this->codes($mine));
  }

  /**
   * Moving a booking locks the place it leaves and the place it goes to.
   */
  public function testMoveLocksBothPlaces(): void {
    $cabin = $this->thing('Cabin', [
      'keyholder_unit' => 'night',
      'keyholder_sleeps' => 4,
      'keyholder_needs_approval' => 1,
    ]);
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $names = [];
    $lock = $this->createMock(LockBackendInterface::class);
    $lock->method('acquire')->willReturnCallback(function (string $name) use (&$names): bool {
      $names[] = $name;
      return TRUE;
    });
    $this->container->set('lock', $lock);
    $this->container->set('keyholder.store', NULL);

    $booking->set('keyholder_things', [$cabin->id()]);
    $this->assertSame([], $this->codes($booking));
    $this->assertEqualsCanonicalizing(['keyholder:' . $this->lodge->id(), 'keyholder:' . $cabin->id()], $names);
  }

  /**
   * The mail about a new request links to it, in Drupal or in a frontend.
   */
  public function testNewRequestMailHasLink(): void {
    $site = 'https://club.example/booking/';
    foreach (['12' => '{uuid}', '16' => '{id}'] as $day => $placeholder) {
      $this->config('keyholder.settings')->set('booking_url', $site . $placeholder)->save();
      $booking = $this->book([$this->rooms[0]], '2027-02-' . $day, '2027-02-' . ($day + 2));
      $this->sentMails();
      $id = $placeholder === '{id}' ? $booking->id() : $booking->uuid();
      $this->assertStringContainsString($site . $id, (string) $this->getMails()[0]['body']);
    }

    $this->config('keyholder.settings')->set('booking_url', '')->save();
    $booking = $this->book([$this->rooms[0]], '2027-02-20', '2027-02-22');
    $this->sentMails();
    $this->assertStringContainsString('/node/' . $booking->id(), (string) $this->getMails()[0]['body']);
  }

  /**
   * Nobody is told about a booking whose save was undone.
   */
  public function testNoMailWhenRolledBack(): void {
    $transaction = $this->container->get('database')->startTransaction();
    $booking = $this->booking([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
    $booking->save();
    $transaction->rollBack();
    unset($transaction);
    $this->assertSame([], $this->sentMails());
  }

  /**
   * Also when only the booking's own save was undone, not the work around it.
   */
  public function testNoMailWhenOnlyTheSaveWasUndone(): void {
    $database = $this->container->get('database');
    $kept = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $this->sentMails();

    $outer = $database->startTransaction();
    $inner = $database->startTransaction();
    $this->booking([$this->court], '2027-02-10T10:00', '2027-02-10T11:00')->save();
    $this->setCurrentUser($this->approver);
    $this->reload($kept)->set('keyholder_state', 'confirmed')->save();
    $inner->rollBack();
    unset($inner);
    $outer->commitOrRelease();
    unset($outer);
    $this->assertSame([], $this->sentMails());
    $this->assertSame('waiting', $this->reload($kept)->get('keyholder_state')->value);

    // Dropping one of two rooms is a change as well.
    $this->rooms[0]->set('keyholder_needs_approval', 0)->save();
    $this->rooms[1]->set('keyholder_needs_approval', 0)->save();
    $both = $this->book([$this->rooms[0], $this->rooms[1]], '2027-02-20', '2027-02-22');
    $this->sentMails();
    foreach ([TRUE, FALSE] as $undone) {
      $outer = $database->startTransaction();
      $inner = $database->startTransaction();
      $this->setCurrentUser($this->member);
      $this->reload($both)->set('keyholder_things', [$this->rooms[0]->id()])->save();
      $undone ? $inner->rollBack() : $inner->commitOrRelease();
      unset($inner);
      $outer->commitOrRelease();
      unset($outer);
      $this->assertCount($undone ? 0 : 1, $this->sentMails());
    }
    $this->setCurrentUser($this->approver);

    // A save that stays still sends its mail.
    $outer = $database->startTransaction();
    $inner = $database->startTransaction();
    $this->reload($kept)->set('keyholder_state', 'confirmed')->save();
    $inner->commitOrRelease();
    unset($inner);
    $outer->commitOrRelease();
    unset($outer);
    $this->assertCount(1, $this->sentMails());
  }

  /**
   * A decline that was undone, then made again, sends one mail.
   */
  #[TestWith(['Working bee that weekend.'], 'for another reason')]
  #[TestWith(['The roof leaks.'], 'for the same reason')]
  public function testOneMailWhenDeclinedAgain(string $reason): void {
    $booking = $this->book([$this->rooms[0]], '2027-02-12', '2027-02-14');
    $this->sentMails();
    $database = $this->container->get('database');
    $outer = $database->startTransaction();
    $inner = $database->startTransaction();
    $this->decide($booking, 'declined', $this->approver, 'The roof leaks.');
    $inner->rollBack();
    unset($inner);
    // The test's cache is in memory, so the rollback did not reach it.
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache([$booking->id()]);
    $this->decide($booking, 'declined', $this->approver, $reason);
    $outer->commitOrRelease();
    unset($outer);
    $this->assertSame(['imogen@example.com: Not this time: Wombat'], $this->sentMails());
    $this->assertStringContainsString($reason, (string) $this->getMails()[0]['body']);
    // Nothing is left behind.
    $this->assertSame([], $this->container->get('keyvalue.database')->get('keyholder.saved')->getAll());
  }

  /**
   * Things group one level deep, so a part has no parts of its own.
   */
  public function testOneLevelOfParts(): void {
    $bunk = Node::create([
      'type' => 'keyholder_thing',
      'title' => 'Bunk',
      'uid' => $this->approver->id(),
      'keyholder_part_of' => $this->rooms[0]->id(),
    ]);
    $this->assertSame(['nested'], $this->codes($bunk));
    $this->assertSame(['nested'], $this->codes($this->lodge->set('keyholder_part_of', $this->court->id())));
    $this->assertSame(['nested'], $this->codes($this->court->set('keyholder_part_of', $this->court->id())));
    $this->assertSame([], $this->codes($this->rooms[0]));

    $this->expectException(EntityStorageException::class);
    $this->expectExceptionMessage('cannot have parts of its own');
    $bunk->save();
  }

}
