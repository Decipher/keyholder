<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\Core\Entity\EntityInterface;
use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\keyholder\Fixtures\Quillbrook;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the demo recipe holds the whole sample club.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class DemoRecipeTest extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The demo matches the sample, and its bookings are private.
   */
  public function testDemo(): void {
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_demo');

    $this->assertSame(Quillbrook::NOW, $this->config('keyholder.settings')->get('frozen_now'));
    $this->assertEquals(Quillbrook::members(), $this->names());
    $this->assertCount(count(Quillbrook::things()), $this->nodes('keyholder_thing'));
    $this->assertCount(count(Quillbrook::closures()), $this->nodes('keyholder_closure'));
    $this->assertCount(count(Quillbrook::seasons()), $this->nodes('keyholder_season'));
    $this->assertSame($this->sampleBookings(), $this->siteBookings());

    // Members sign in with the password from the README.
    $this->drupalGet('user/login');
    $this->submitForm(['name' => Quillbrook::ME, 'pass' => 'quillbrook'], 'Log in');
    foreach ($this->nodes('keyholder_booking') as $booking) {
      $this->drupalGet($booking->toUrl());
      $this->assertSession()->statusCodeEquals($booking->getOwner()->getAccountName() === Quillbrook::ME ? 200 : 403);
    }
  }

  /**
   * The people on the site, without the first account.
   *
   * @return array<string, string>
   *   Names by username.
   */
  private function names(): array {
    $users = $this->container->get('entity_type.manager')->getStorage('user')->loadMultiple();
    unset($users[0], $users[1]);
    $names = [];
    foreach ($users as $user) {
      $names[$user->getAccountName()] = (string) $user->getDisplayName();
    }
    return $names;
  }

  /**
   * The nodes of one type.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The nodes.
   */
  private function nodes(string $type): array {
    return $this->container->get('entity_type.manager')->getStorage('node')->loadByProperties(['type' => $type]);
  }

  /**
   * Every sample booking, as one line of text each.
   *
   * @return string[]
   *   The bookings in order.
   */
  private function sampleBookings(): array {
    $labels = array_map(fn (array $row): string => $row['thing']->label, Quillbrook::things());
    $lines = [];
    foreach (Quillbrook::bookings() as $b) {
      $things = array_map(fn (string $id): string => $labels[$id], $b->things);
      $lines[] = implode(' ', [implode('+', $things), $b->start, $b->end, $b->member, $b->people, $b->state]);
    }
    sort($lines);
    return $lines;
  }

  /**
   * Every booking on the site, as one line of text each.
   *
   * @return string[]
   *   The bookings in order.
   */
  private function siteBookings(): array {
    $lines = [];
    foreach ($this->nodes('keyholder_booking') as $node) {
      $things = array_map(fn (EntityInterface $thing): string => (string) $thing->label(), $node->get('keyholder_things')->referencedEntities());
      $lines[] = implode(' ', [
        implode('+', $things),
        $node->get('keyholder_start')->value,
        $node->get('keyholder_end')->value,
        $node->getOwner()->getAccountName(),
        $node->get('keyholder_people')->value,
        $node->get('keyholder_state')->value,
      ]);
    }
    sort($lines);
    return $lines;
  }

}
