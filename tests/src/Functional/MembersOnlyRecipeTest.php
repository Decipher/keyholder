<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\media\Entity\Media;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests a site that shows nothing until somebody signs in.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class MembersOnlyRecipeTest extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The River cabin.
   */
  private NodeInterface $cabin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->applyRecipe($this->recipe('keyholder_druxt'));
    $this->applyRecipe($this->recipe('keyholder_demo'));
    $found = $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['title' => 'River cabin']);
    $cabin = reset($found);
    $this->assertInstanceOf(NodeInterface::class, $cabin);
    $this->cabin = $cabin;
  }

  /**
   * A visitor sees nothing, and a member sees what they always did.
   */
  public function testNothingWithoutLogin(): void {
    // Drupal keeps these pages for the next visitor.
    foreach ($this->addresses() as $path => $query) {
      $this->assertStringContainsString('River cabin', (string) $this->visit($path, $query)->getBody(), $path);
    }

    $this->applyRecipe($this->recipe('keyholder_members_only'));
    $this->assertClosed();

    // Another recipe cannot open it again by accident.
    $visitor = Role::load(AccountInterface::ANONYMOUS_ROLE);
    $this->assertInstanceOf(Role::class, $visitor);
    foreach (['access content', 'access user profiles', 'view media'] as $permission) {
      $visitor->grantPermission($permission);
    }
    $visitor->save();
    $this->assertClosed();
    $things = Json::decode((string) $this->visit('jsonapi/node/keyholder_thing')->getBody());
    $this->assertSame([], $things['data']);
    $people = (string) $this->visit('jsonapi/user/user')->getBody();
    $this->assertStringNotContainsString('imogen', $people);

    // A visitor can still get to the login form.
    $this->drupalGet('user/login');
    $this->submitForm(['name' => 'imogen', 'pass' => 'quillbrook'], 'Log in');
    foreach ($this->addresses() as $path => $query) {
      $this->drupalGet($path, ['query' => $query]);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->responseContains('River cabin');
    }
    $this->drupalLogout();

    $this->config('keyholder.settings')->set('members_only', FALSE)->save();
    foreach ($this->addresses() as $path => $query) {
      $this->assertStringContainsString('River cabin', (string) $this->visit($path, $query)->getBody(), $path);
    }
  }

  /**
   * Pictures need a login too.
   */
  public function testPictures(): void {
    $old = $this->picture('public');
    $this->assertSame(200, $this->visitUrl($old->createFileUrl(FALSE))->getStatusCode());
    $this->applyRecipe($this->recipe('keyholder_members_only'));

    $scheme = $this->config('field.storage.media.field_media_image')->get('settings.uri_scheme');
    $this->assertSame('private', $scheme);
    $url = $this->picture($scheme)->createFileUrl(FALSE);
    $this->assertSame(403, $this->visitUrl($url)->getStatusCode());
    $this->drupalLogin($this->member());
    $this->drupalGet($url);
    $this->assertSession()->statusCodeEquals(200);

    // The older picture is still open, so the status report says so.
    $this->drupalLogin($this->rootUser);
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Some files are public');
    $this->assertSession()->pageTextNotContains('Anybody can create an account');
    $old->delete();
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Visitors see nothing until they sign in');
    $this->config('user.settings')->set('register', 'visitors')->save();
    $this->drupalGet('admin/reports/status');
    $this->assertSession()->pageTextContains('Anybody can create an account');
  }

  /**
   * Somebody who makes an account sees nothing until it is approved.
   */
  public function testNewAccountsWait(): void {
    $this->applyRecipe($this->recipe('keyholder_members_only'));
    $this->drupalGet('user/register');
    $this->submitForm(['name' => 'stranger', 'mail' => 'stranger@example.com'], 'Create new account');
    $this->assertSession()->pageTextContains('pending approval');
    $found = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'stranger']);
    $account = reset($found);
    $this->assertInstanceOf(UserInterface::class, $account);
    $this->assertTrue($account->isBlocked());
  }

  /**
   * Where a visitor to an open site finds the cabin.
   *
   * @return array<string, array<string, mixed>>
   *   The query of each path.
   */
  private function addresses(): array {
    return [
      'things' => [],
      'things/river-cabin' => [],
      'jsonapi/node/keyholder_thing' => ['page[limit]' => 50],
      'jsonapi/node/keyholder_thing/' . $this->cabin->uuid() => [],
      'jsonapi/views/things/page_1' => [],
      'router/translate-path' => ['path' => '/things/river-cabin'],
    ];
  }

  /**
   * Checks that no address says anything about the cabin.
   */
  private function assertClosed(): void {
    foreach ($this->addresses() as $path => $query) {
      $body = (string) $this->visit($path, $query)->getBody();
      $this->assertStringNotContainsString('River cabin', $body, $path);
      $this->assertStringNotContainsString('keyholder_description', $body, $path);
    }
  }

  /**
   * Adds a picture to the cabin.
   */
  private function picture(string $scheme): FileInterface {
    $source = $this->root . '/core/themes/olivero/screenshot.png';
    $uri = $this->container->get('file_system')->copy($source, $scheme . '://cabin.png');
    $file = File::create(['uri' => $uri, 'status' => 1]);
    $file->save();
    $media = Media::create([
      'bundle' => 'image',
      'name' => 'The cabin',
      'field_media_image' => ['target_id' => $file->id(), 'alt' => 'The cabin'],
    ]);
    $media->save();
    $this->cabin->set('keyholder_image', $media)->save();
    return $file;
  }

  /**
   * A member who can log in here.
   */
  private function member(): UserInterface {
    $account = $this->drupalCreateUser();
    $account->addRole('keyholder_member')->save();
    return $account;
  }

  /**
   * The directory of a recipe.
   */
  private function recipe(string $name): string {
    return dirname(__DIR__, 3) . '/recipes/' . $name;
  }

  /**
   * Asks for a path as a visitor.
   *
   * @param string $path
   *   The path.
   * @param array<string, mixed> $query
   *   The query.
   */
  private function visit(string $path, array $query = []): ResponseInterface {
    return $this->visitUrl($this->buildUrl($path, ['query' => $query, 'absolute' => TRUE]));
  }

  /**
   * Asks for an address as a visitor.
   */
  private function visitUrl(string $url): ResponseInterface {
    return $this->getHttpClient()->request('GET', $url, [RequestOptions::HTTP_ERRORS => FALSE]);
  }

}
