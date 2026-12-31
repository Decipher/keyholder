<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\Core\Url;
use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\WaitTerminateTestTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests signing in with an emailed code.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class EmailCodeRecipeTest extends BrowserTestBase {

  use AssertMailTrait;
  use RecipeTestTrait;
  use WaitTerminateTestTrait;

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
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_email_code');
    // The mail goes out after the response.
    $this->setWaitForTerminate();
    $this->member = $this->drupalCreateUser();
  }

  /**
   * A member signs in on Drupal's own pages, and lands where they were going.
   */
  public function testForm(): void {
    $this->drupalGet('user/login', ['query' => ['destination' => Url::fromRoute('user.pass')->toString()]]);
    $this->clickLink('Email me a code instead');

    // The answer is the same for an address nobody has.
    $this->submitForm(['mail' => 'nobody@example.com'], 'Email me a code');
    $this->assertSession()->pageTextContains('If nobody@example.com belongs to a member, a code is on its way.');
    $this->assertSame([], $this->getMails());
    $this->submitForm(['code' => 'AAA-AAA'], 'Log in');
    $this->assertSession()->pageTextContains('That code did not work.');

    $this->submitForm([], 'Start again');
    $this->submitForm(['mail' => $this->member->getEmail()], 'Email me a code');
    $this->assertSession()->pageTextContains('If ' . $this->member->getEmail() . ' belongs to a member, a code is on its way.');
    $this->submitForm(['code' => 'AAA-AAA'], 'Log in');
    $this->assertSession()->pageTextContains('That code did not work.');
    $this->submitForm(['code' => $this->code()], 'Log in');
    $this->assertSession()->addressEquals('user/password');
    $this->assertSession()->pageTextContains((string) $this->member->getEmail());

    // Nobody signs in twice.
    $this->drupalGet('user/login/code');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * The form refuses a visitor who asks for too many codes.
   */
  public function testTooManyCodes(): void {
    $this->config('magic_code.settings')->set('flood_creation.ip_limit', 1)->save();
    $this->assertSame(204, $this->post('user/login/code', ['mail' => 'nobody@example.com'])->getStatusCode());
    $this->drupalGet('user/login/code');
    $this->submitForm(['mail' => 'nobody@example.com'], 'Email me a code');
    $this->assertSession()->pageTextContains('Too many codes were asked for.');
    $this->assertSame(429, $this->post('user/login/code', ['mail' => 'nobody@example.com'])->getStatusCode());
  }

  /**
   * A decoupled site gets the same answers as from Drupal's own JSON login.
   */
  public function testJson(): void {
    $known = $this->post('user/login/code', ['mail' => $this->member->getEmail()]);
    $unknown = $this->post('user/login/code', ['mail' => 'nobody@example.com']);
    $this->assertSame([204, 204], [$known->getStatusCode(), $unknown->getStatusCode()]);
    $this->assertCount(1, $this->getMails());
    $code = $this->code();

    $wrong = $this->post('user/login/code/check', ['name' => $this->member->getEmail(), 'pass' => 'AAA-AAA']);
    $nobody = $this->post('user/login/code/check', ['name' => 'nobody@example.com', 'pass' => 'AAA-AAA']);
    $this->assertSame([400, 400], [$wrong->getStatusCode(), $nobody->getStatusCode()]);
    $this->assertSame((string) $wrong->getBody(), (string) $nobody->getBody());
    $this->assertSame(400, $this->post('user/login/code/check', ['name' => $this->member->getEmail()])->getStatusCode());

    $jar = new CookieJar();
    $right = $this->post('user/login/code/check', ['name' => $this->member->getEmail(), 'pass' => $code], $jar);
    $this->assertSame(200, $right->getStatusCode(), (string) $right->getBody());
    $session = Json::decode((string) $right->getBody());
    $this->assertSame($this->member->id(), $session['current_user']['uid']);

    // The session is real, and its token ends it.
    $left = $this->getHttpClient()->request('POST', $this->buildUrl('user/logout', [
      'query' => ['_format' => 'json', 'token' => $session['logout_token']],
    ]), [RequestOptions::COOKIES => $jar, RequestOptions::HTTP_ERRORS => FALSE]);
    $this->assertSame(204, $left->getStatusCode());
  }

  /**
   * The code in the last mail.
   */
  private function code(): string {
    $mails = $this->getMails();
    $last = end($mails);
    $this->assertIsArray($last);
    return trim(explode("\n\n", $last['body'])[1]);
  }

  /**
   * Sends JSON as a visitor.
   *
   * @param string $path
   *   The path.
   * @param array<string, string|null> $data
   *   What to send.
   * @param \GuzzleHttp\Cookie\CookieJar|null $jar
   *   Keeps the session.
   */
  private function post(string $path, array $data, ?CookieJar $jar = NULL): ResponseInterface {
    return $this->getHttpClient()->request('POST', $this->buildUrl($path, ['query' => ['_format' => 'json']]), [
      RequestOptions::JSON => $data,
      RequestOptions::HTTP_ERRORS => FALSE,
    ] + ($jar instanceof CookieJar ? [RequestOptions::COOKIES => $jar] : []));
  }

}
