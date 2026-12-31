<?php

declare(strict_types=1);

namespace Drupal\keyholder;

use Drupal\keyholder\Rules\Booking;
use Drupal\Core\Database\Connection;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;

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
  ) {}

  /**
   * Queues mails from an outcome, once its booking is really saved.
   *
   * A save that is rolled back sends nothing.
   */
  public function queue(array $mails): void {
    if (!$this->database->inTransaction()) {
      array_push($this->queue, ...$mails);
      return;
    }
    $this->database->transactionManager()->addPostTransactionCallback(function (bool $saved) use ($mails): void {
      if ($saved) {
        array_push($this->queue, ...$mails);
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
