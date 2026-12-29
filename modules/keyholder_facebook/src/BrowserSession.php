<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Session\SessionManagerInterface;

/**
 * Closes the Drupal session in this browser.
 *
 * This is not a logout. Simple OAuth cancels every token of somebody who logs
 * out, on all their devices.
 */
final readonly class BrowserSession {

  public function __construct(
    private AccountProxyInterface $currentUser,
    private SessionManagerInterface $sessionManager,
  ) {}

  /**
   * Closes the session, if somebody is signed in.
   */
  public function close(): void {
    if ($this->currentUser->isAuthenticated()) {
      $this->sessionManager->destroy();
      $this->currentUser->setAccount(new AnonymousUserSession());
    }
  }

}
