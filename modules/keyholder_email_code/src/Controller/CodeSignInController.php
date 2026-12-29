<?php

declare(strict_types=1);

namespace Drupal\keyholder_email_code\Controller;

use Drupal\user\UserInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Controller\ControllerBase;
use Drupal\keyholder_email_code\CodeSignIn;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * Signs members in with an emailed code from a decoupled site.
 */
final class CodeSignInController extends ControllerBase {

  public function __construct(
    private readonly CodeSignIn $signIn,
    private readonly CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * Sends a code to the address in "mail".
   */
  public function send(Request $request): Response {
    if (!$this->signIn->send($this->read($request, 'mail'))) {
      throw new TooManyRequestsHttpException(NULL, 'Too many codes were asked for. Try again later.');
    }
    return new Response('', Response::HTTP_NO_CONTENT);
  }

  /**
   * Signs in the address in "name" with the code in "pass".
   *
   * The fields and the answer are those of Drupal's own JSON login, so a site
   * that uses that one can use this one.
   */
  public function check(Request $request): JsonResponse {
    $account = $this->signIn->check($this->read($request, 'name'), $this->read($request, 'pass'));
    if (!$account instanceof UserInterface) {
      throw new BadRequestHttpException('Unrecognized email address or code.');
    }
    $this->signIn->logIn($account);
    return new JsonResponse([
      'current_user' => [
        'uid' => $account->id(),
        'roles' => $account->getRoles(),
        'name' => $account->getAccountName(),
      ],
      'csrf_token' => $this->csrfToken->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
      'logout_token' => $this->csrfToken->get('user/logout'),
    ]);
  }

  /**
   * Reads one piece of text from a JSON body.
   */
  private function read(Request $request, string $key): string {
    $data = Json::decode($request->getContent());
    $value = is_array($data) ? $data[$key] ?? NULL : NULL;
    if (!is_string($value) || trim($value) === '') {
      throw new BadRequestHttpException(sprintf('Missing %s.', $key));
    }
    return trim($value);
  }

}
