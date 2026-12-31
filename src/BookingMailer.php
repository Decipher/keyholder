<?php

declare(strict_types=1);

namespace Drupal\keyholder;

use Drupal\keyholder\Rules\Booking;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Database\Connection;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sends booking mails after the request, once everything is saved.
 *
 * A mail that fails is logged. It never undoes a booking.
 */
final class BookingMailer implements DestructableInterface {

  /**
   * The mails to send.
   *
   * @var array<int, array{to: string, template: string, booking: \Drupal\keyholder\Rules\Booking}>
   */
  private array $queue = [];

  public function __construct(
    private readonly MailManagerInterface $mailManager,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly BookingStore $store,
    private readonly Connection $database,
    // The mark has to be undone with the booking, so it is in its database.
    #[Autowire(service: 'keyvalue.database')]
    private readonly KeyValueFactoryInterface $keyValue,
  ) {}

  /**
   * Queues mails from an outcome, once its booking is really saved.
   *
   * A save that is rolled back sends nothing, also when only that save is
   * undone and the transaction around it goes on. Drupal still calls back
   * then, so a mark saved with the booking tells whether it was kept.
   */
  public function queue(array $mails): void {
    if ($mails === [] || !$this->database->inTransaction()) {
      array_push($this->queue, ...$mails);
      return;
    }
    $marks = $this->keyValue->get('keyholder.saved');
    $mark = Crypt::randomBytesBase64(16);
    $marks->set($mark, TRUE);
    $this->database->transactionManager()->addPostTransactionCallback(function (bool $saved) use ($mails, $marks, $mark): void {
      if ($saved && $marks->has($mark)) {
        array_push($this->queue, ...$mails);
        $marks->delete($mark);
      }
    });
  }

  /**
   * The mails queued and not sent yet, for tests.
   */
  public function pending(): array {
    return $this->queue;
  }

  /**
   * Sends the queue once the response has gone.
   */
  public function destruct(): void {
    $queue = $this->queue;
    $this->queue = [];
    foreach ($queue as $mail) {
      try {
        $this->send($mail['to'], $mail['template'], $mail['booking']);
      }
      catch (\Throwable $e) {
        $this->loggerFactory->get('keyholder')->error('Could not send the @template mail for booking @id: @message', [
          '@template' => $mail['template'],
          '@id' => $mail['booking']->id,
          '@message' => $e->getMessage(),
        ]);
      }
    }
  }

  /**
   * Sends one mail to the member or to the approvers.
   */
  private function send(string $to, string $template, Booking $booking): void {
    $users = $this->entityTypeManager->getStorage('user');
    $recipients = [];
    if ($to === 'member') {
      $recipients = [$booking->member];
    }
    else {
      $context = $this->store->context($booking->things);
      foreach ($booking->things as $id) {
        array_push($recipients, ...$context->approvers($context->things[$id]));
      }
    }
    foreach ($users->loadMultiple(array_unique($recipients)) as $user) {
      if ($user->getEmail()) {
        $this->mailManager->mail('keyholder', $template, $user->getEmail(), $user->getPreferredLangcode(), ['booking' => $booking]);
      }
    }
  }

}
