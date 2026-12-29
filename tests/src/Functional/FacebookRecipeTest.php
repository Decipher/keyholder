<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Behat\Mink\Driver\BrowserKitDriver;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\social_auth\Entity\SocialAuth;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests signing in with Facebook.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class FacebookRecipeTest extends BrowserTestBase {

  use AssertMailTrait;
  use RecipeTestTrait;

  /**
   * Where the decoupled site takes its code.
   */
  private const string CALLBACK = 'http://localhost:3000/callback';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A member.
   */
  private UserInterface $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_facebook');
    $this->container->get('module_installer')->install(['keyholder_facebook_test']);
    $this->member = $this->drupalCreateUser([], 'wren');
  }

  /**
   * A matching email address signs nobody in until they log in once.
   */
  public function testLinking(): void {
    // Nothing to press until the site has a Facebook app.
    $this->drupalGet('user/login');
    $this->assertSession()->linkNotExists('Continue with Facebook');
    $this->config('social_auth_facebook.settings')
      ->set('client_id', 'app')->set('client_secret', 'secret')->set('graph_version', '20.0')->save();
    $this->drupalGet('user/login', ['query' => ['destination' => base_path() . 'user/password']]);
    $this->assertSession()->linkByHrefExists('user/login/facebook?destination=');

    // Somebody else logs in, so nothing is linked.
    $other = $this->drupalCreateUser([], 'finch');
    $this->facebook('1001', (string) $this->member->getEmail());
    $this->assertSession()->pageTextContains('Log in once to link the two.');
    $this->submitForm(['name' => 'finch', 'pass' => $other->pass_raw], 'Log in');
    $this->assertSession()->pageTextNotContains('Facebook is linked');
    $this->assertSame([], $this->links());
    $this->drupalLogout();

    // The member logs in, lands where they were going, and is linked.
    $this->facebook('1001', (string) $this->member->getEmail(), base_path() . 'user/password');
    $this->assertSame([], $this->links());
    $this->submitForm(['name' => 'wren', 'pass' => $this->member->pass_raw], 'Log in');
    $this->assertSession()->addressEquals('user/password');
    $this->assertSession()->pageTextContains('Facebook is linked to your account.');
    $this->assertSame([(int) $this->member->id()], $this->links());
    $this->drupalLogout();

    // From now on Facebook is enough, whatever its email address is.
    $this->facebook('1001', 'moved@example.com');
    $this->assertSession()->addressEquals('user/' . $this->member->id());

    // Two hours later is too late to link.
    $this->drupalLogout();
    $this->facebook('1002', (string) $other->getEmail());
    $this->assertSession()->pageTextContains('Log in once to link the two.');
    $database = $this->container->get('database');
    foreach ($database->select('sessions', 's')->fields('s', ['sid', 'session'])->execute()->fetchAllKeyed() as $sid => $session) {
      $earlier = preg_replace('/(s:4:"time";i:)\d+/', '${1}' . (time() - 7200), (string) $session);
      $database->update('sessions')->fields(['session' => $earlier])->condition('sid', $sid)->execute();
    }
    $this->submitForm(['name' => 'finch', 'pass' => $other->pass_raw], 'Log in');
    $this->assertSession()->pageTextNotContains('Facebook is linked');
    $this->assertSession()->addressEquals('user/' . $other->id());
    $this->assertSame([(int) $this->member->id()], $this->links());
  }

  /**
   * A new person waits for approval, and the administrator hears about it.
   */
  public function testNewPerson(): void {
    $this->facebook('2001', 'new@example.com');
    $this->assertSession()->pageTextContains("needs administrator's approval");
    $accounts = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['mail' => 'new@example.com']);
    $account = reset($accounts);
    $this->assertInstanceOf(UserInterface::class, $account);
    $this->assertTrue($account->isBlocked());
    $this->assertSame(['authenticated'], $account->getRoles());
    $this->assertCount(2, $this->getMails(['module' => 'user']));

    // Still nothing on a second try, and no second account.
    $this->facebook('2001', 'new@example.com');
    $this->assertSession()->pageTextContains('has not been approved yet');

    $account->activate()->save();
    $this->facebook('2001', 'new@example.com');
    $this->assertSession()->addressEquals('user/' . $account->id());
  }

  /**
   * A decoupled site gets its code, and no Drupal session is left open.
   */
  public function testAuthorize(): void {
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_druxt');
    $keys = $this->siteDirectory . '/keys';
    mkdir($keys);
    $this->container->get('simple_oauth.key.generator')->generateKeys($keys);
    $this->config('simple_oauth.settings')
      ->set('private_key', $this->root . '/' . $keys . '/private.key')
      ->set('public_key', $this->root . '/' . $keys . '/public.key')
      ->save();
    $this->member->addRole('keyholder_member')->save();

    // Somebody else is still signed in here. They are not linked.
    $this->drupalLogin($this->drupalCreateUser([], 'finch'));
    $this->follow(FALSE);
    $verifier = Crypt::randomBytesBase64(48);
    $this->drupalGet('oauth/authorize/facebook', [
      'query' => [
        'response_type' => 'code',
        'client_id' => 'keyholder',
        'redirect_uri' => self::CALLBACK,
        'code_challenge' => Crypt::hashBase64($verifier),
        'code_challenge_method' => 'S256',
        'state' => 'a state long enough',
      ],
    ]);
    $this->drupalGet($this->getAbsoluteUrl($this->location()));
    $this->comeBack($this->location(), '3001', (string) $this->member->getEmail());
    $this->drupalGet($this->getAbsoluteUrl($this->location()));
    $this->assertSession()->pageTextContains('Log in once to link the two.');
    $this->submitForm(['name' => 'wren', 'pass' => $this->member->pass_raw], 'Log in');
    $this->assertSame([(int) $this->member->id()], $this->links());

    $this->drupalGet($this->getAbsoluteUrl($this->location()));
    $this->assertStringStartsWith(self::CALLBACK . '?', $this->location());
    parse_str((string) parse_url($this->location(), PHP_URL_QUERY), $answer);
    $this->assertSame('a state long enough', $answer['state']);
    $this->drupalGet('user/login');
    $this->assertSession()->fieldExists('pass');

    // The code still works.
    $response = $this->getHttpClient()->request('POST', $this->buildUrl('oauth/token'), [
      RequestOptions::FORM_PARAMS => [
        'grant_type' => 'authorization_code',
        'client_id' => 'keyholder',
        'redirect_uri' => self::CALLBACK,
        'code' => $answer['code'],
        'code_verifier' => $verifier,
      ],
      RequestOptions::HTTP_ERRORS => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

    // A request that goes wrong leaves no session open either.
    $this->drupalGet('oauth/authorize/facebook', ['query' => ['response_type' => 'code']]);
    $this->drupalGet($this->getAbsoluteUrl($this->location()));
    $this->comeBack($this->location(), '3001', (string) $this->member->getEmail());
    $this->drupalGet($this->getAbsoluteUrl($this->location()));
    $this->assertSession()->statusCodeEquals(400);
    $this->drupalGet('user/login');
    $this->assertSession()->fieldExists('pass');
  }

  /**
   * Goes to Facebook and comes back as somebody.
   */
  private function facebook(string $id, string $mail, ?string $destination = NULL): void {
    $this->follow(FALSE);
    $this->drupalGet('user/login/facebook', ['query' => array_filter(['destination' => $destination])]);
    $there = $this->location();
    $this->follow(TRUE);
    $this->comeBack($there, $id, $mail);
  }

  /**
   * Comes back from Facebook's address as somebody.
   */
  private function comeBack(string $there, string $id, string $mail): void {
    $this->assertStringStartsWith('https://www.facebook.com/', $there);
    parse_str((string) parse_url($there, PHP_URL_QUERY), $sent);
    $code = base64_encode((string) json_encode(['id' => $id, 'name' => 'Robin ' . $id, 'email' => $mail]));
    $this->drupalGet('user/login/facebook/callback', ['query' => ['code' => $code, 'state' => $sent['state']]]);
  }

  /**
   * The accounts that have Facebook linked.
   *
   * @return int[]
   *   Their ids.
   */
  private function links(): array {
    $accounts = [];
    foreach ($this->container->get('entity_type.manager')->getStorage('social_auth')->loadMultiple() as $link) {
      $this->assertInstanceOf(SocialAuth::class, $link);
      $accounts[] = $link->getUserId();
    }
    return $accounts;
  }

  /**
   * Whether the browser follows redirects.
   */
  private function follow(bool $follow): void {
    $driver = $this->getSession()->getDriver();
    $this->assertInstanceOf(BrowserKitDriver::class, $driver);
    $driver->getClient()->followRedirects($follow);
    $this->maximumMetaRefreshCount = $follow ? NULL : 0;
  }

  /**
   * Where the last answer redirects to.
   */
  private function location(): string {
    return (string) $this->getSession()->getResponseHeader('Location');
  }

}
