<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\Core\Recipe\Recipe;
use Drupal\Core\Recipe\RecipeRunner;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;

/**
 * Sets up things, bookings and closures, with the clock pinned.
 *
 * It is 9:40 am on Tuesday 9 February 2027. There is a court booked at once
 * by the hour, and a lodge with two rooms booked by the night on approval.
 */
abstract class KeyholderKernelTestBase extends KernelTestBase {

  use AssertMailTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'text',
    'filter',
    'options',
    'path',
    'path_alias',
    'serialization',
    'file',
    'jsonapi',
    'office_hours',
    'keyholder',
  ];

  /**
   * A member who books.
   */
  protected UserInterface $member;

  /**
   * Another member.
   */
  protected UserInterface $other;

  /**
   * The approver of every thing.
   */
  protected UserInterface $approver;

  /**
   * A thing booked at once, by the hour.
   */
  protected NodeInterface $court;

  /**
   * A thing booked through its rooms.
   */
  protected NodeInterface $lodge;

  /**
   * The lodge's rooms.
   *
   * @var \Drupal\node\NodeInterface[]
   */
  protected array $rooms = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    // Creates the table, as MySQL cannot in a transaction. Sites have it.
    $this->container->get('keyvalue.database')->get('keyholder.saved')->set('table', TRUE);
    $this->container->get('keyvalue.database')->get('keyholder.saved')->delete('table');
    $this->installConfig(['system', 'user', 'node', 'filter', 'keyholder']);
    $this->config('keyholder.settings')->set('frozen_now', '2027-02-09T09:40')->set('timezone', 'Australia/Melbourne')->save();
    $this->config('system.site')->set('mail', 'club@example.com')->save();
    $this->installConfig(['jsonapi']);
    RecipeRunner::processRecipe(Recipe::createFromDirectory(dirname(__DIR__, 3) . '/recipes/keyholder_base'));

    // User 1 may do anything, so nobody in these tests is user 1.
    $this->createUser();
    $permissions = ['access content', 'create keyholder_booking content', 'edit own keyholder_booking content'];
    $this->member = $this->person('imogen', $permissions);
    $this->other = $this->person('rosa', $permissions);
    $this->approver = $this->person('petra', $permissions);

    $this->court = $this->thing('Court', [
      'keyholder_unit' => 'hour',
      'keyholder_sleeps' => 4,
      'keyholder_max_length' => 2,
      'keyholder_needs_approval' => 0,
      'keyholder_open_hours' => array_map(
        fn (int $day): array => ['day' => $day, 'starthours' => 700, 'endhours' => 2100],
        range(0, 6),
      ),
    ]);
    $this->lodge = $this->thing('Lodge', [
      'keyholder_unit' => 'night',
      'keyholder_needs_approval' => 1,
      'keyholder_booked_by_parts' => 1,
    ]);
    foreach (['Wombat', 'Wagtail'] as $name) {
      $this->rooms[] = $this->thing($name, [
        'keyholder_part_of' => $this->lodge->id(),
        'keyholder_sleeps' => 2,
        'keyholder_approvers' => [],
      ]);
    }
    $this->setCurrentUser($this->member);
  }

  /**
   * Creates an active user with an email address.
   *
   * @param string $name
   *   The user name.
   * @param string[] $permissions
   *   What they may do.
   */
  protected function person(string $name, array $permissions): UserInterface {
    return $this->createUser($permissions, $name, FALSE, ['mail' => $name . '@example.com']);
  }

  /**
   * Creates a thing, approved by the approver unless told otherwise.
   *
   * @param string $label
   *   Its name.
   * @param array<string, mixed> $values
   *   Field values.
   */
  protected function thing(string $label, array $values): NodeInterface {
    $node = Node::create($values + [
      'type' => 'keyholder_thing',
      'title' => $label,
      'uid' => $this->approver->id(),
      'keyholder_approvers' => [$this->approver->id()],
    ]);
    $node->save();
    return $node;
  }

  /**
   * A booking that is not saved yet.
   *
   * @param \Drupal\node\NodeInterface[] $things
   *   What to book.
   * @param string $start
   *   When it starts.
   * @param string $end
   *   When it ends.
   * @param \Drupal\Core\Session\AccountInterface|null $for
   *   Who it is for. The member unless told otherwise.
   */
  protected function booking(array $things, string $start, string $end, ?AccountInterface $for = NULL): NodeInterface {
    return Node::create([
      'type' => 'keyholder_booking',
      'uid' => ($for ?? $this->member)->id(),
      'keyholder_things' => array_map(fn (NodeInterface $thing) => $thing->id(), $things),
      'keyholder_start' => $start,
      'keyholder_end' => $end,
      'keyholder_people' => 2,
    ]);
  }

  /**
   * Saves a booking as the person it is for.
   *
   * @param \Drupal\node\NodeInterface[] $things
   *   What to book.
   * @param string $start
   *   When it starts.
   * @param string $end
   *   When it ends.
   * @param \Drupal\user\UserInterface|null $for
   *   Who it is for. The member unless told otherwise.
   */
  protected function book(array $things, string $start, string $end, ?UserInterface $for = NULL): NodeInterface {
    $this->setCurrentUser($for ?? $this->member);
    $booking = $this->booking($things, $start, $end, $for);
    $booking->save();
    return $this->reload($booking);
  }

  /**
   * Moves a booking to another state, as somebody.
   */
  protected function decide(NodeInterface $booking, string $state, AccountInterface $as, ?string $reason = NULL): NodeInterface {
    $this->setCurrentUser($as);
    $booking = $this->reload($booking);
    $booking->set('keyholder_state', $state)->set('keyholder_reason', $reason)->save();
    return $this->reload($booking);
  }

  /**
   * Reads a node again from storage.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $fresh = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $fresh);
    return $fresh;
  }

  /**
   * The codes of the rules a booking breaks.
   *
   * @return array<int, string|null>
   *   The violation codes.
   */
  protected function codes(NodeInterface $booking): array {
    $codes = [];
    foreach ($booking->validate() as $violation) {
      $codes[] = $violation->getCode();
    }
    return $codes;
  }

  /**
   * Sends what is queued, and lists who was told what.
   *
   * @return string[]
   *   One "address: subject" for each mail.
   */
  protected function sentMails(): array {
    $this->container->get('state')->set('system.test_mail_collector', []);
    $this->container->get('keyholder.mailer')->destruct();
    return array_map(fn (array $mail): string => $mail['to'] . ': ' . $mail['subject'], array_values($this->getMails()));
  }

}
