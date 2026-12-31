<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\keyholder\Fixtures\RecordingLock;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Tests how bookings of one place wait for each other.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class LockTest extends KeyholderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('keyholder_test.lock', RecordingLock::class)->setPublic(TRUE);
    $container->setAlias('lock', 'keyholder_test.lock')->setPublic(TRUE);
  }

  /**
   * The lock service.
   */
  private function lock(): RecordingLock {
    $lock = $this->container->get('keyholder_test.lock');
    $this->assertInstanceOf(RecordingLock::class, $lock);
    return $lock;
  }

  /**
   * Somebody else can take the lock first, more than once.
   */
  public function testTriesAgain(): void {
    $lock = $this->lock();
    $lock->refuse = 2;
    $this->assertSame([], $this->codes($this->booking([$this->court], '2027-02-10T10:00', '2027-02-10T11:00')));
    $this->assertSame(0, $lock->refuse);
    $this->assertSame(['keyholder:' . $this->court->id()], $lock->held());
  }

  /**
   * The next booking does not wait for this one's mails.
   */
  #[TestWith([FALSE], 'saved')]
  #[TestWith([TRUE], 'undone')]
  public function testEndsWithTheSave(bool $undone): void {
    $lock = $this->lock();
    $names = ['keyholder:' . $this->court->id()];
    $booking = $this->booking([$this->court], '2027-02-10T10:00', '2027-02-10T11:00');
    // The check keeps the lock for the save.
    $this->assertSame([], $this->codes($booking));
    $this->assertSame($names, $lock->held());

    $transaction = $this->container->get('database')->startTransaction();
    $booking->save();
    $this->assertSame($names, $lock->held());
    $undone ? $transaction->rollBack() : $transaction->commitOrRelease();
    unset($transaction);
    $this->assertSame([], $lock->held());
  }

}
