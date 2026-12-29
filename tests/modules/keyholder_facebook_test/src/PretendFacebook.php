<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook_test;

use Drupal\social_auth_facebook\Plugin\Network\FacebookAuth;
use GuzzleHttp\Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Provider\Facebook;
use Psr\Http\Message\RequestInterface;

/**
 * Answers as Facebook does, without the network.
 *
 * The code that Facebook would send back is the person, as JSON in base64.
 */
final class PretendFacebook extends FacebookAuth {

  /**
   * {@inheritdoc}
   */
  protected function initSdk(): mixed {
    return new Facebook([
      'clientId' => 'app',
      'clientSecret' => 'secret',
      'redirectUri' => $this->getCallbackUrl()->setAbsolute()->toString(),
      'graphApiVersion' => 'v20.0',
    ], ['httpClient' => new Client(['handler' => self::answer(...)])]);
  }

  /**
   * Gives back the code as the token, and the person in the token.
   */
  private static function answer(RequestInterface $request): PromiseInterface {
    parse_str($request->getUri()->getQuery() . '&' . $request->getBody(), $sent);
    $body = str_ends_with($request->getUri()->getPath(), '/access_token')
      ? json_encode(['access_token' => $sent['fb_exchange_token'] ?? $sent['code'], 'token_type' => 'bearer'])
      : base64_decode(is_string($sent['access_token']) ? $sent['access_token'] : '');
    return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) $body));
  }

}
