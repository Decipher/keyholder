<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\LocalRedirectResponse;
use Drupal\Core\Url;
use Drupal\keyholder_facebook\BrowserSession;
use Drupal\keyholder_facebook\EventSubscriber\EndSessionSubscriber;
use Symfony\Component\HttpFoundation\Request;

/**
 * Starts a decoupled site's sign-in at Facebook, not at the login page.
 */
final class AuthorizeController extends ControllerBase {

  public function __construct(
    private readonly BrowserSession $browserSession,
  ) {}

  /**
   * Takes what /oauth/authorize takes, and goes there after Facebook.
   */
  public function start(Request $request): LocalRedirectResponse {
    // Somebody else may still be signed in here. Social Auth would link this
    // person's Facebook to them.
    $this->browserSession->close();
    $authorize = Url::fromRoute('oauth2_token.authorize', [], ['query' => $request->query->all() + [EndSessionSubscriber::PARAMETER => 1]])->toString(TRUE)->getGeneratedUrl();
    $facebook = Url::fromRoute('social_auth.network.redirect', ['network' => 'facebook'], ['query' => ['destination' => $authorize]]);
    $response = new LocalRedirectResponse($facebook->toString(TRUE)->getGeneratedUrl());
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

}
