<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook\EventSubscriber;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\keyholder_facebook\BrowserSession;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Ends the Drupal session once a decoupled site has its code.
 *
 * Facebook comes back to Drupal's own address, where the decoupled site cannot
 * end the session. On a shared computer the next person would find it open.
 */
final readonly class EndSessionSubscriber implements EventSubscriberInterface {

  /**
   * The query parameter that asks for this.
   */
  public const string PARAMETER = 'keyholder_end_session';

  public function __construct(
    private RouteMatchInterface $routeMatch,
    private BrowserSession $browserSession,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => 'respond'];
  }

  /**
   * Closes the session when the site gets its answer, or the request fails.
   *
   * A page that opens normally is the consent form, which needs the session.
   */
  public function respond(ResponseEvent $event): void {
    if ($event->isMainRequest()
      && $this->routeMatch->getRouteName() === 'oauth2_token.authorize'
      && $event->getRequest()->query->has(self::PARAMETER)
      && !$event->getResponse()->isSuccessful()) {
      $this->browserSession->close();
    }
  }

}
