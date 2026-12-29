<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Functional;

use Drupal\FunctionalTests\Core\Recipe\RecipeTestTrait;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the base recipe on a new site, through its forms.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class BaseRecipeTest extends BrowserTestBase {

  use RecipeTestTrait;

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * An administrator sets up a lodge, and a member asks for a room.
   */
  public function testSetUpAndBook(): void {
    $this->applyRecipe(dirname(__DIR__, 3) . '/recipes/keyholder_base');
    $this->config('keyholder.settings')->set('frozen_now', '2027-02-09T09:40')->save();
    $this->assertFalse($this->config('jsonapi.settings')->get('read_only'));
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('node')->loadMultiple());

    $petra = $this->person('petra', 'keyholder_approver');
    $imogen = $this->person('imogen', 'keyholder_member');
    $rosa = $this->person('rosa', 'keyholder_member');

    $this->drupalLogin($this->rootUser);
    $lodge = $this->add('keyholder_thing', [
      'title[0][value]' => 'Lodge',
      'keyholder_booked_by_parts[value]' => TRUE,
      'keyholder_unit' => 'night',
      'keyholder_needs_approval' => '1',
      'keyholder_approvers[0][target_id]' => 'petra (' . $petra->id() . ')',
    ]);
    // Only what the room does differently is filled in.
    $room = $this->add('keyholder_thing', [
      'title[0][value]' => 'Wombat',
      'keyholder_part_of[0][target_id]' => 'Lodge (' . $lodge->id() . ')',
      'keyholder_sleeps[0][value]' => 2,
    ]);
    $this->assertTrue($room->get('keyholder_needs_approval')->isEmpty());
    $this->assertTrue($room->get('keyholder_self_approval')->isEmpty());

    $season = $this->add('keyholder_season', [
      'title[0][value]' => 'Easter',
      'keyholder_things[0][target_id]' => 'Lodge (' . $lodge->id() . ')',
      'keyholder_season_start[0][value]' => '03-01',
      'keyholder_season_end[0][value]' => '05-01',
      'keyholder_arrival_days[5]' => TRUE,
      'keyholder_departure_days[7]' => TRUE,
    ]);
    $this->assertTrue($season->get('keyholder_needs_approval')->isEmpty());

    $this->drupalLogin($imogen);
    $this->drupalGet('node/add/keyholder_booking');
    foreach (['keyholder_asked_at[0][value]', 'keyholder_decided_at[0][value]', 'keyholder_decided_by[0][target_id]'] as $field) {
      $this->assertSession()->fieldNotExists($field);
    }
    $request = [
      'keyholder_things[0][target_id]' => 'Wombat (' . $room->id() . ')',
      'keyholder_start[0][value]' => '2027-03-05',
      'keyholder_end[0][value]' => '2027-03-07',
      'keyholder_people[0][value]' => 3,
      'keyholder_state' => 'confirmed',
    ];
    $this->submitForm($request, 'Save');
    $this->assertSession()->pageTextContains('Up to 2 people.');
    // 6 March 2027 is a Saturday.
    $this->submitForm(['keyholder_start[0][value]' => '2027-03-06', 'keyholder_people[0][value]' => 2], 'Save');
    $this->assertSession()->pageTextContains('Wombat cannot start on that day of the week.');
    $booking = $this->add('keyholder_booking', ['keyholder_people[0][value]' => 2] + $request);
    // The room follows the lodge, so its request waits for the approver,
    // whatever state the member picks.
    $this->assertSame('waiting', $booking->get('keyholder_state')->value);

    $this->assertReads($booking, $rosa, 403);
    $this->assertReads($booking, $petra, 200);
    $this->drupalLogout();
    $this->drupalGet($booking->toUrl());
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * Creates somebody with a role from the recipe.
   */
  private function person(string $name, string $role): UserInterface {
    return $this->drupalCreateUser([], $name, FALSE, ['roles' => [$role]]);
  }

  /**
   * Adds content through its form.
   *
   * @param string $type
   *   The content type.
   * @param array<string, mixed> $values
   *   What to fill in.
   */
  private function add(string $type, array $values): NodeInterface {
    $this->drupalGet('node/add/' . $type);
    $this->submitForm($values, 'Save');
    $this->assertSession()->statusMessageContains('has been created', 'status');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $nodes = $storage->loadMultiple();
    ksort($nodes);
    $node = end($nodes);
    $this->assertInstanceOf(NodeInterface::class, $node);
    $this->assertSame($type, $node->bundle());
    return $node;
  }

  /**
   * Checks what somebody gets when they open a booking.
   */
  private function assertReads(NodeInterface $booking, UserInterface $as, int $status): void {
    $this->drupalLogin($as);
    $this->drupalGet($booking->toUrl());
    $this->assertSession()->statusCodeEquals($status);
  }

}
