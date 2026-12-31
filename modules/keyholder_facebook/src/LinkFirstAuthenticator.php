<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook;

use Drupal\Core\Url;
use Drupal\social_auth\User\UserAuthenticator;
use Drupal\social_auth\User\UserManager;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Asks for a normal sign-in before it links an existing account.
 *
 * Social Auth signs anybody in whose email address matches an account. That
 * would let somebody in who only controls the address at Facebook.
 */
final class LinkFirstAuthenticator extends UserAuthenticator {

  /**
   * Where the session keeps what to link.
   */
  public const string PENDING = 'keyholder_facebook.pending';

  /**
   * {@inheritdoc}
   */
  public function authenticateWithEmail(string $email, string $provider_user_id, string $token, ?array $data): bool {
    $account = $this->userManager instanceof UserManager ? $this->userManager->loadUserByProperty('mail', $email) : FALSE;
    if (!$account) {
      return FALSE;
    }
    $this->dataHandler->getSession()->set(self::PENDING, [
      'account' => $account->id(),
      'data' => $data,
      'person' => $provider_user_id,
      'plugin' => $this->getPluginId(),
      'time' => time(),
      'token' => $token,
    ]);
    $this->messenger->addStatus($this->t('An account here already uses the email address of your Facebook account. Log in once to link the two. After that, Facebook is enough.'));
    $destination = $this->dataHandler->get('login_destination');
    $this->dataHandler->set('login_destination', NULL);
    $this->response = new RedirectResponse(Url::fromRoute('user.login', [], ['query' => array_filter(['destination' => $destination])])->toString());
    return TRUE;
  }

  /**
   * {@inheritdoc}
   *
   * Social Auth goes to a bare path, which is wrong for a site in a
   * subdirectory.
   */
  protected function getPostLoginRedirection(): RedirectResponse {
    $path = (string) $this->configFactory->get('social_auth.settings')->get('post_login');
    if (!$this->dataHandler->get('login_destination') && str_starts_with($path, '/')) {
      $this->setDestination(Url::fromUserInput($path)->toString());
    }
    return parent::getPostLoginRedirection();
  }

}
