<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Crypt;
use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\keyholder\Fixtures\Quillbrook;
use Drupal\views\Entity\View;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests what a Druxt site gets from the Druxt recipe.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class DruxtRecipeTest extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * Where the sample Druxt site takes members after they sign in.
   */
  private const string CALLBACK = 'http://localhost:3000/callback';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A visitor finds things and never bookings, and a member can sign in.
   */
  public function testDruxtSite(): void {
    $recipes = dirname(__DIR__, 3) . '/recipes/';
    $this->applyRecipe($recipes . 'keyholder_druxt');
    $this->applyRecipe($recipes . 'keyholder_demo');

    // The front page is a list of things, without the rooms of the lodge.
    $front = $this->json('router/translate-path', ['path' => '/']);
    $this->assertSame('keyholder_things', $front['view']['view_id'] ?? NULL);
    $listed = array_map(fn (array $thing): string => $thing['attributes']['title'], $this->json('jsonapi/views/things/page_1')['data']);
    $expected = [];
    foreach (Quillbrook::things() as $row) {
      if ($row['thing']->parent === NULL) {
        $expected[] = $row['thing']->label;
      }
    }
    $this->assertEqualsCanonicalizing($expected, $listed);

    // Every thing has an address, and the menu leads to the calendar.
    $cabin = $this->json('router/translate-path', ['path' => '/things/river-cabin']);
    $this->assertSame('keyholder_thing', $cabin['entity']['bundle']);
    $menu = $this->json('jsonapi/menu_items/main')['data'];
    // Drupal can be in a subdirectory.
    $this->assertContains(base_path() . 'calendar', array_map(fn (array $item): string => $item['attributes']['url'], $menu));

    // A visitor can read about pictures, and an administrator can add one.
    $this->assertArrayHasKey('keyholder_image', $this->json('jsonapi/node/keyholder_thing/' . $cabin['entity']['uuid'])['data']['relationships']);
    $this->json('jsonapi/media/image');
    $this->checkPictures($cabin['entity']['uuid']);
    $this->checkPages($listed);

    // Bookings stay private, whichever way somebody asks.
    $this->assertSame([], $this->json('jsonapi/node/keyholder_booking')['data']);
    $booking = $this->bookingOf('marek');
    $this->drupalGet('jsonapi/node/keyholder_booking/' . $booking->uuid());
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet('router/translate-path', ['query' => ['path' => '/node/' . $booking->id()]]);
    $this->assertNotSame(200, $this->getSession()->getStatusCode());
    $this->assertSession()->responseNotContains('marek');

    // A member sees their own.
    $token = $this->token(Quillbrook::ME);
    $own = $this->json('jsonapi/node/keyholder_booking', ['include' => 'uid'], $token);
    $this->assertNotSame([], $own['data']);
    $owners = array_filter($own['included'], fn (array $item): bool => $item['type'] === 'user--user');
    $this->assertSame([Quillbrook::members()[Quillbrook::ME]], array_values(array_map(fn (array $user): string => $user['attributes']['display_name'], $owners)));

    // Signing out cancels the token, and ends the Drupal session behind it.
    $revoked = $this->ask('POST', 'oauth/revoke', [
      RequestOptions::FORM_PARAMS => [
        'token' => $token,
        'token_type_hint' => 'access_token',
        'client_id' => 'keyholder',
      ],
    ]);
    $this->assertSame(200, $revoked->getStatusCode());
    $refused = $this->ask('GET', 'jsonapi/node/keyholder_booking', [
      RequestOptions::HEADERS => ['Authorization' => 'Bearer ' . $token],
    ]);
    $this->assertSame(401, $refused->getStatusCode());
    $session = [RequestOptions::COOKIES => $this->getSessionCookies()];
    $logout_token = (string) $this->ask('GET', 'session/logout/token', $session)->getBody();
    $left = $this->ask('POST', 'user/logout', $session + [
      RequestOptions::QUERY => ['_format' => 'json', 'token' => $logout_token],
    ]);
    $this->assertSame(204, $left->getStatusCode());
    $this->drupalGet('user/login');
    $this->assertSession()->fieldExists('pass');

    $this->drupalLogin($this->rootUser);
    $this->drupalGet('node/add/keyholder_thing');
    $this->assertSession()->buttonExists('Add media');
  }

  /**
   * A picture shows in the list and on the page of its thing.
   */
  private function checkPictures(string $uuid): void {
    $uri = $this->container->get('file_system')->copy($this->root . '/core/tests/fixtures/files/image-1.png', 'public://cabin.png');
    $file = File::create(['uri' => $uri]);
    $file->setPermanent();
    $file->save();
    $picture = Media::create([
      'bundle' => 'image',
      'name' => 'The cabin',
      'field_media_image' => ['target_id' => $file->id(), 'alt' => 'A cabin by the river'],
    ]);
    $picture->save();
    $cabin = $this->container->get('entity.repository')->loadEntityByUuid('node', $uuid);
    $this->assertInstanceOf(NodeInterface::class, $cabin);
    $cabin->set('keyholder_image', $picture)->save();
    foreach (['things', 'things/river-cabin'] as $path) {
      $this->drupalGet($path);
      $this->assertSession()->elementExists('css', 'img[alt="A cabin by the river"]');
    }
  }

  /**
   * Things that do not fit on the first page are on the next one.
   *
   * @param string[] $listed
   *   The names of the things, in order.
   */
  private function checkPages(array $listed): void {
    $view = $this->container->get('entity_type.manager')->getStorage('view')->load('keyholder_things');
    $this->assertInstanceOf(View::class, $view);
    $display = &$view->getDisplay('default');
    $display['display_options']['pager']['options']['items_per_page'] = 1;
    $view->save();
    $this->drupalGet('things');
    $this->clickLink('Next page');
    $this->assertSession()->linkExistsExact($listed[1]);
    $this->assertSession()->linkNotExistsExact($listed[0]);
    $display['display_options']['pager']['options']['items_per_page'] = 50;
    $view->save();
  }

  /**
   * Reads JSON as a visitor, or with a token.
   *
   * @param string $path
   *   The path.
   * @param array<string, string> $query
   *   The query.
   * @param string|null $token
   *   An access token.
   *
   * @return array<string, mixed>
   *   What the site answered.
   */
  private function json(string $path, array $query = [], ?string $token = NULL): array {
    $response = $this->getHttpClient()->request('GET', $this->buildUrl($path, ['query' => $query]), [
      RequestOptions::HEADERS => $token === NULL ? [] : ['Authorization' => 'Bearer ' . $token],
      RequestOptions::HTTP_ERRORS => FALSE,
    ]);
    $body = (string) $response->getBody();
    $this->assertSame(200, $response->getStatusCode(), $body);
    return Json::decode($body);
  }

  /**
   * Sends a request, and gives back any answer.
   *
   * @param string $method
   *   The method.
   * @param string $path
   *   The path.
   * @param array<string, mixed> $options
   *   Guzzle's options.
   */
  private function ask(string $method, string $path, array $options): ResponseInterface {
    return $this->getHttpClient()->request($method, $this->buildUrl($path), $options + [RequestOptions::HTTP_ERRORS => FALSE]);
  }

  /**
   * A booking somebody made.
   */
  private function bookingOf(string $name): NodeInterface {
    $manager = $this->container->get('entity_type.manager');
    $users = $manager->getStorage('user')->loadByProperties(['name' => $name]);
    $bookings = $manager->getStorage('node')->loadByProperties([
      'type' => 'keyholder_booking',
      'uid' => array_key_first($users),
    ]);
    $booking = reset($bookings);
    $this->assertInstanceOf(NodeInterface::class, $booking);
    return $booking;
  }

  /**
   * Signs a member in the way a Druxt site does.
   */
  private function token(string $name): string {
    $keys = $this->siteDirectory . '/keys';
    mkdir($keys);
    $this->container->get('simple_oauth.key.generator')->generateKeys($keys);
    $this->config('simple_oauth.settings')
      ->set('private_key', $this->root . '/' . $keys . '/private.key')
      ->set('public_key', $this->root . '/' . $keys . '/public.key')
      ->save();

    $this->drupalGet('user/login');
    $this->submitForm(['name' => $name, 'pass' => 'quillbrook'], 'Log in');
    $verifier = Crypt::randomBytesBase64(48);
    $answer = $this->getHttpClient()->request('GET', $this->buildUrl('oauth/authorize', [
      'query' => [
        'response_type' => 'code',
        'client_id' => 'keyholder',
        'redirect_uri' => self::CALLBACK,
        'code_challenge' => Crypt::hashBase64($verifier),
        'code_challenge_method' => 'S256',
        'state' => 'a state long enough',
      ],
    ]), [
      RequestOptions::ALLOW_REDIRECTS => FALSE,
      RequestOptions::COOKIES => $this->getSessionCookies(),
    ]);
    $location = $answer->getHeaderLine('Location');
    $this->assertStringStartsWith(self::CALLBACK . '?', $location);
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $response = $this->getHttpClient()->request('POST', $this->buildUrl('oauth/token'), [
      RequestOptions::FORM_PARAMS => [
        'grant_type' => 'authorization_code',
        'client_id' => 'keyholder',
        'redirect_uri' => self::CALLBACK,
        'code' => $query['code'],
        'code_verifier' => $verifier,
      ],
      RequestOptions::HTTP_ERRORS => FALSE,
    ]);
    $body = (string) $response->getBody();
    $this->assertSame(200, $response->getStatusCode(), $body);
    return Json::decode($body)['access_token'];
  }

}
