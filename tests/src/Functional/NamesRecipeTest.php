<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests showing members by the name they give.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class NamesRecipeTest extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * A member gives a name, changes it and takes it away again.
   */
  public function testName(): void {
    // Somebody who joined before the recipe was applied.
    $member = $this->drupalCreateUser([], 'wren');
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_names');
    $this->assertSame('wren', $this->shown((int) $member->id()));

    $this->drupalLogin($member);
    foreach (["Wren O'Dell" => "Wren O'Dell", 'Tom & <b>Jo</b>' => 'Tom & Jo', '' => 'wren'] as $typed => $shown) {
      $this->drupalGet('user/' . $member->id() . '/edit');
      $this->submitForm(['Name' => $typed], 'Save');
      $this->assertSession()->pageTextContains('The changes have been saved.');
      $this->assertSame($shown, $this->shown((int) $member->id()));
    }
  }

  /**
   * The name others see, read again from storage.
   */
  private function shown(int $id): string {
    $this->rebuildAll();
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    return (string) $storage->load($id)?->getDisplayName();
  }

}
