<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the demo of two houses that three households share.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class HousesDemoRecipeTest extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The houses are there, nothing overlaps, and stays are private.
   */
  public function testDemo(): void {
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_demo_houses');

    $houses = array_map(static fn (NodeInterface $house): string => (string) $house->label(), $this->nodes('bookable'));
    sort($houses);
    $this->assertSame(['Ridge House', 'Saltgrass House'], $houses);

    // Two households never have the same house on the same night.
    $stays = $this->nodes('booking');
    $ends = [];
    foreach ($stays as $stay) {
      if ($stay->get('field_state')->value !== 'confirmed') {
        continue;
      }
      $house = $stay->get('field_things')->target_id;
      $this->assertGreaterThanOrEqual($ends[$house] ?? '', $stay->get('field_start')->value);
      $ends[$house] = $stay->get('field_end')->value;
    }
    $this->assertCount(2, $ends);

    // A household sees its own stays, and the one who approves sees them all.
    foreach (['wren', 'maeve'] as $name) {
      $this->drupalGet('user/login');
      $this->submitForm(['name' => $name, 'pass' => 'quillbrook'], 'Log in');
      foreach ($stays as $stay) {
        $this->drupalGet($stay->toUrl());
        $this->assertSession()->statusCodeEquals($name === 'maeve' || $stay->getOwner()->getAccountName() === $name ? 200 : 403);
      }
      $this->drupalGet('user/logout');
      $this->submitForm([], 'Log out');
    }
  }

  /**
   * The nodes of one type, in order of their start.
   *
   * @return \Drupal\node\NodeInterface[]
   *   The nodes.
   */
  private function nodes(string $type): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $query = $storage->getQuery()->accessCheck(FALSE)->condition('type', $type);
    if ($type === 'booking') {
      $query->sort('field_start');
    }
    return $storage->loadMultiple($query->execute());
  }

}
