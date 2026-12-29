<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook\EventSubscriber;

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\social_auth\Event\SocialAuthEvents;
use Drupal\social_auth\Event\UserEvent;
use Drupal\user\NotificationHandler;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Tells the administrator about an account that waits for approval.
 *
 * Drupal does this for its own registration form. Social Auth does not.
 */
final readonly class NewAccountSubscriber implements EventSubscriberInterface {

  public function __construct(
    // Drupal 11.4 does not have it.
    private ?NotificationHandler $notifications = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [SocialAuthEvents::USER_CREATED => 'created'];
  }

  /**
   * Sends Drupal's own mails about a new account.
   */
  public function created(UserEvent $event): void {
    $account = $event->getUser();
    if ($account->isActive()) {
      return;
    }
    DeprecationHelper::backwardsCompatibleCall(
      \Drupal::VERSION,
      '11.5.0',
      fn (): ?bool => $this->notifications?->sendRegisterPendingApproval($account),
      fn () => _user_mail_notify('register_pending_approval', $account),
    );
  }

}
