<?php

declare(strict_types=1);

namespace Drupal\keyholder\Hook;

use Drupal\keyholder\Rules\Violation;
use Drupal\keyholder\BookingMailer;
use Drupal\keyholder\BookingStore;
use Drupal\keyholder\Field\AvailabilityItemList;
use Drupal\keyholder\Field\HistoryItemList;
use Drupal\keyholder\Field\TimezoneItemList;
use Drupal\keyholder\Steps;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldConfigBase;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Wires the booking rules into node saves, access and JSON:API.
 */
final class BookingHooks {

  /**
   * Booking fields only the rules set.
   */
  private const array SYSTEM_FIELDS = ['keyholder_asked_at', 'keyholder_decided_by', 'keyholder_decided_at'];

  /**
   * Fields that say something about a member, so few people see them.
   */
  private const array PRIVATE_FIELDS = ['member_history', 'keyholder_rotation', 'keyholder_rotation_from'];

  /**
   * What the text fields take, by content type: a pattern and an example.
   */
  private const array FORMATS = [
    'keyholder_thing' => [
      'keyholder_ahead' => [self::PERIOD, 'P14D'],
      'keyholder_start_time' => [self::CLOCK, '14:00'],
      'keyholder_end_time' => [self::CLOCK, '10:00'],
    ],
    'keyholder_closure' => [
      'keyholder_start' => [self::MOMENT, '2027-03-01'],
      'keyholder_end' => [self::MOMENT, '2027-03-02'],
    ],
    'keyholder_season' => [
      'keyholder_ahead' => [self::PERIOD, 'P14D'],
      'keyholder_season_start' => [self::DAY, '12-20'],
      'keyholder_season_end' => [self::DAY, '02-01'],
      'keyholder_open_before' => [self::PERIOD, 'P2M'],
    ],
  ];

  /**
   * An ISO 8601 period in whole days or longer.
   */
  private const string PERIOD = '/^P(?=\d)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?$/D';

  /**
   * A time of day.
   */
  private const string CLOCK = '/^([01]\d|2[0-3]):[0-5]\d$/D';

  /**
   * A day that every year has, so not 29 February.
   */
  private const string DAY = '/^((0[13578]|1[02])-(0[1-9]|[12]\d|3[01])|(0[469]|11)-(0[1-9]|[12]\d|30)|02-(0[1-9]|1\d|2[0-8]))$/D';

  /**
   * A date, or a date and time.
   */
  private const string MOMENT = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])(T([01]\d|2[0-3]):[0-5]\d)?$/D';

  /**
   * Outcomes waiting for their node to save.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, \Drupal\keyholder\Rules\Outcome>
   */
  private \WeakMap $outcomes;

  /**
   * Saves the rules make themselves.
   *
   * @var \WeakMap<\Drupal\node\NodeInterface, bool>
   */
  private \WeakMap $systemSaves;

  public function __construct(
    private readonly BookingStore $store,
    private readonly BookingMailer $mailer,
    private readonly Steps $steps,
    private readonly AccountInterface $currentUser,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {
    $this->outcomes = new \WeakMap();
    $this->systemSaves = new \WeakMap();
  }

  /**
   * Checks every node save against the rules, on every write path.
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    $entity_types['node']->addConstraint('Keyholder');
  }

  /**
   * Adds availability to things, and the member's history to bookings.
   */
  #[Hook('entity_bundle_field_info')]
  public function entityBundleFieldInfo(EntityTypeInterface $entity_type, string $bundle): array {
    if ($entity_type->id() !== 'node') {
      return [];
    }
    if ($bundle === 'keyholder_booking') {
      return [
        'member_history' => BaseFieldDefinition::create('keyholder_history')
          ->setName('member_history')
          ->setTargetEntityTypeId('node')
          ->setTargetBundle('keyholder_booking')
          ->setLabel(new TranslatableMarkup('Member history'))
          ->setDescription(new TranslatableMarkup("The member's past share of each season here. Approvers only."))
          ->setComputed(TRUE)
          ->setReadOnly(TRUE)
          ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
          ->setClass(HistoryItemList::class),
      ];
    }
    if ($bundle !== 'keyholder_thing') {
      return [];
    }
    return [
      'timezone' => BaseFieldDefinition::create('string')
        ->setName('timezone')
        ->setTargetEntityTypeId('node')
        ->setTargetBundle('keyholder_thing')
        ->setLabel(new TranslatableMarkup('Time zone'))
        ->setDescription(new TranslatableMarkup('The time zone its start and end times are in.'))
        ->setComputed(TRUE)
        ->setReadOnly(TRUE)
        ->setClass(TimezoneItemList::class),
      'availability' => BaseFieldDefinition::create('keyholder_slot')
        ->setName('availability')
        ->setTargetEntityTypeId('node')
        ->setTargetBundle('keyholder_thing')
        ->setLabel(new TranslatableMarkup('Availability'))
        ->setDescription(new TranslatableMarkup('When it is taken, waiting or closed, from now on. Never who booked.'))
        ->setComputed(TRUE)
        ->setReadOnly(TRUE)
        ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
        ->setClass(AvailabilityItemList::class),
    ];
  }

  /**
   * Refuses text the rules cannot read, such as "2 weeks" for a period.
   */
  #[Hook('entity_bundle_field_info_alter')]
  public function entityBundleFieldInfoAlter(array &$fields, EntityTypeInterface $entity_type, string $bundle): void {
    if ($entity_type->id() !== 'node') {
      return;
    }
    foreach (self::FORMATS[$bundle] ?? [] as $name => [$pattern, $example]) {
      if (isset($fields[$name]) && $fields[$name] instanceof FieldConfigBase) {
        $fields[$name]->addPropertyConstraints('value', [
          'Regex' => [
            'pattern' => $pattern,
            'message' => new TranslatableMarkup('Write this like @example.', ['@example' => $example]),
          ],
        ]);
      }
    }
  }

  /**
   * Applies the rules before a booking is saved, under the lock.
   *
   * The constraint has already checked this on JSON:API and form saves. This
   * runs again inside the lock, and covers code that saves without
   * validating first.
   */
  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    if ($node->isSyncing() || isset($this->systemSaves[$node])) {
      return;
    }
    if ($node->bundle() === 'keyholder_thing' && $this->store->nestsTooDeep($node)) {
      throw new EntityStorageException('Something that is part of another thing cannot have parts of its own.');
    }
    if ($node->bundle() !== 'keyholder_booking') {
      return;
    }
    if (!$this->store->lock($node)) {
      throw new EntityStorageException('Someone else is booking the same thing right now. Try again.');
    }
    $outcome = $this->steps->evaluate($node, $this->currentUser) ?? $this->store->evaluate($node, $this->currentUser);
    if (!$outcome->ok()) {
      throw new EntityStorageException(implode(' ', array_map(fn (Violation $v): string => $v->text(), $outcome->violations)));
    }
    $this->store->apply($node, $outcome->booking);
    $this->steps->stamp($node, $this->currentUser);
    $this->outcomes[$node] = $outcome;
  }

  /**
   * Gives a new booking a title, so it passes validation. Presave replaces it.
   */
  #[Hook('node_create')]
  public function nodeCreate(NodeInterface $node): void {
    if ($node->bundle() === 'keyholder_booking' && !$node->label()) {
      $node->setTitle('Booking');
    }
  }

  /**
   * Follows up a new booking.
   */
  #[Hook('node_insert')]
  public function nodeInsert(NodeInterface $node): void {
    $this->afterSave($node);
  }

  /**
   * Follows up a changed booking.
   */
  #[Hook('node_update')]
  public function nodeUpdate(NodeInterface $node): void {
    $this->afterSave($node);
  }

  /**
   * Drops cached availability when something is deleted.
   */
  #[Hook('node_delete')]
  public function nodeDelete(NodeInterface $node): void {
    $this->steps->forget($node);
    if (in_array($node->bundle(), ['keyholder_booking', 'keyholder_closure', 'keyholder_thing', 'keyholder_season'], TRUE)) {
      $this->cacheTagsInvalidator->invalidateTags([BookingStore::CACHE_TAG]);
    }
  }

  /**
   * Saves the requests an acceptance declined, then queues the mails.
   */
  private function afterSave(NodeInterface $node): void {
    if (in_array($node->bundle(), ['keyholder_booking', 'keyholder_closure', 'keyholder_thing', 'keyholder_season'], TRUE)) {
      $this->cacheTagsInvalidator->invalidateTags([BookingStore::CACHE_TAG]);
    }
    $outcome = $this->outcomes[$node] ?? NULL;
    unset($this->outcomes[$node]);
    if ($outcome === NULL) {
      return;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    foreach ($outcome->declined as $declined) {
      $other = $storage->load($declined->id);
      if ($other instanceof NodeInterface) {
        $this->store->apply($other, $declined);
        $this->systemSaves[$other] = TRUE;
        try {
          $other->save();
        }
        finally {
          unset($this->systemSaves[$other]);
        }
      }
    }
    // A new booking had no id when its mail was written.
    $this->mailer->queue(array_map(fn (array $mail): array => ['booking' => $mail['booking']->with(['id' => $mail['booking']->id ?? (string) $node->id()])] + $mail, $outcome->mails));
  }

  /**
   * Tags every thing, so its availability is rebuilt when bookings change.
   */
  #[Hook('node_load')]
  public function nodeLoad(array $entities): void {
    foreach ($entities as $node) {
      if ($node->bundle() === 'keyholder_thing') {
        // Bookings change availability, and so does time passing.
        $node->addCacheTags([BookingStore::CACHE_TAG]);
        $node->mergeCacheMaxAge($this->store->cacheFor());
      }
    }
  }

  /**
   * Lets a booking be seen by its member, its things' approvers and admins.
   */
  #[Hook('node_access_records')]
  public function nodeAccessRecords(NodeInterface $node): array {
    if ($node->bundle() !== 'keyholder_booking') {
      return [];
    }
    $grant = fn (string $realm, int $gid): array => [
      'realm' => $realm,
      'gid' => $gid,
      'grant_view' => 1,
      'grant_update' => 1,
      'grant_delete' => 0,
    ];
    $grants = [$grant('keyholder_member', (int) $node->getOwnerId()), $grant('keyholder_admin', 1)];
    // By thing, not by approver, so a new approver sees older bookings too.
    foreach (array_unique(array_column($node->get('keyholder_things')->getValue(), 'target_id')) as $id) {
      $grants[] = $grant('keyholder_approver', (int) $id);
    }
    return $grants;
  }

  /**
   * Refuses a booking to anyone but its member, its approvers and admins.
   *
   * Grants keep bookings out of lists. This also holds if they are stale.
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $operation, AccountInterface $account): AccessResultInterface {
    if ($node->bundle() !== 'keyholder_booking') {
      return AccessResult::neutral();
    }
    $allowed = $account->hasPermission('administer bookings')
      || $account->hasPermission('bypass node access')
      || ($account->isAuthenticated() && (string) $node->getOwnerId() === (string) $account->id())
      || $this->store->approvesAny($node, $account);
    return AccessResult::forbiddenIf(!$allowed)
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($node)
      ->addCacheTags([BookingStore::CACHE_TAG]);
  }

  /**
   * Keeps the names of members from people who have no need of them.
   *
   * Core lets anyone read any name, so JSON:API would list every member.
   */
  #[Hook('user_access')]
  public function userAccess(UserInterface $user, string $operation, AccountInterface $account): AccessResultInterface {
    if ($operation !== 'view label' || $user->isAnonymous()) {
      return AccessResult::neutral();
    }
    $allowed = (string) $user->id() === (string) $account->id()
      || $account->hasPermission('access user profiles')
      || $account->hasPermission('administer users')
      || $account->hasPermission('administer bookings')
      || $this->store->seesName($user, $account);
    return AccessResult::forbiddenIf(!$allowed)
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheTags([BookingStore::CACHE_TAG]);
  }

  /**
   * Matches people with the bookings they may see.
   */
  #[Hook('node_grants')]
  public function nodeGrants(AccountInterface $account): array {
    if ($account->isAnonymous()) {
      return [];
    }
    return array_filter([
      'keyholder_member' => [(int) $account->id()],
      'keyholder_approver' => $this->store->approvedBy($account),
      'keyholder_admin' => $account->hasPermission('administer bookings') ? [1] : [],
    ]);
  }

  /**
   * Keeps the fields the rules set out of clients' hands.
   *
   * Core keeps one answer from each module, so every field is judged here.
   *
   * @param string $operation
   *   What is being done, such as 'edit'.
   * @param \Drupal\Core\Field\FieldDefinitionInterface $field_definition
   *   The field.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Who is doing it.
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface>|null $items
   *   The values, when there are any.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    // Base fields such as uid have no target bundle, so ask the entity.
    $bundle = $field_definition->getTargetBundle() ?? $items?->getEntity()->bundle();
    $name = $field_definition->getName();
    $node = $items?->getEntity();
    if ($operation === 'view' && $node instanceof NodeInterface && in_array($name, Steps::PRIVATE_FIELDS, TRUE)) {
      return $this->stepAccess($node, $account);
    }
    if ($operation === 'view' && $node instanceof NodeInterface && in_array($name, self::PRIVATE_FIELDS, TRUE)) {
      return $this->viewAccess($name, $node, $account);
    }
    if ($operation !== 'edit' || $field_definition->getTargetEntityTypeId() !== 'node' || $bundle !== 'keyholder_booking') {
      return AccessResult::neutral();
    }
    if (in_array($name, self::SYSTEM_FIELDS, TRUE)) {
      return AccessResult::forbidden('Set by the booking rules.');
    }
    $admin = $account->hasPermission('administer bookings');
    $booking = $items?->getEntity();
    if ($name === 'uid') {
      // Only an approver of every thing may book for someone else, and only
      // when the booking is made. Nobody but an admin moves it later.
      $allowed = $admin || ($booking instanceof NodeInterface && $booking->isNew() && $this->store->approvesAll($booking, $account));
      // Core only lets "administer nodes" set the author, so say yes here.
      return ($allowed ? AccessResult::allowed() : AccessResult::forbidden('Only an approver can book for someone else.'))
        ->cachePerPermissions()->cachePerUser()->setCacheMaxAge(0);
    }
    if ($name === 'keyholder_reason') {
      // A reason comes from whoever declines or cancels for the club.
      $allowed = $admin || ($booking instanceof NodeInterface && $this->store->approvesAll($booking, $account));
      return AccessResult::forbiddenIf(!$allowed)->cachePerPermissions()->cachePerUser()->setCacheMaxAge(0);
    }
    return AccessResult::neutral();
  }

  /**
   * Stops JSON:API from filtering or sorting by a value that is private.
   *
   * There is no node or person to check here, only the field. A list that
   * gets shorter would tell anyone who asks what the value is.
   */
  #[Hook('jsonapi_entity_field_filter_access')]
  public function filterAccess(FieldDefinitionInterface $field_definition, AccountInterface $account): AccessResultInterface {
    $name = $field_definition->getName();
    [$private, $permission] = match ($field_definition->getTargetEntityTypeId()) {
      'node' => [in_array($name, [...self::PRIVATE_FIELDS, ...Steps::PRIVATE_FIELDS], TRUE), 'administer bookings'],
      'user' => [in_array($name, ['name', 'keyholder_display_name'], TRUE), 'access user profiles'],
      default => [FALSE, ''],
    };
    if (!$private) {
      return AccessResult::neutral();
    }
    $allowed = $account->hasPermission('administer bookings')
      || $account->hasPermission($permission)
      || ($field_definition->getTargetEntityTypeId() === 'user' && $account->hasPermission('administer users'));
    return AccessResult::forbiddenIf(!$allowed, 'This field is private.')->cachePerPermissions();
  }

  /**
   * Hides a member's history, and whose turn it is, from everyone else.
   */
  private function viewAccess(string $name, NodeInterface $node, AccountInterface $account): AccessResultInterface {
    $allowed = $account->hasPermission('administer bookings') || match ($name) {
      'member_history' => $this->store->approvesAll($node, $account),
      default => $this->store->sharesTurns($node, $account),
    };
    return AccessResult::forbiddenIf(!$allowed)
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheTags([BookingStore::CACHE_TAG])
      // A season joins the history on its first day.
      ->setCacheMaxAge($this->store->cacheFor());
  }

  /**
   * Hides steps and ticks, which may hold a key code, from everyone else.
   */
  private function stepAccess(NodeInterface $node, AccountInterface $account): AccessResultInterface {
    $allowed = $node->bundle() === 'keyholder_booking' ? $this->steps->seesBooking($node, $account) : $this->steps->seesThing($node, $account);
    // A guest gains and loses the steps as days pass.
    return AccessResult::forbiddenIf(!$allowed)
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($node)
      ->addCacheTags([BookingStore::CACHE_TAG, 'config:keyholder.settings'])
      ->setCacheMaxAge($this->store->cacheFor());
  }

  /**
   * Writes the booking mails. They link to the booking and hold no secrets.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    /** @var \Drupal\keyholder\Rules\Booking $booking */
    $booking = $params['booking'];
    $context = $this->store->context($booking->things);
    $things = implode(', ', array_map(fn (string $id) => $context->things[$id]->label ?? $id, $booking->things));
    $when = $booking->start . ' to ' . $booking->end;
    $subjects = [
      'requested' => "A request for $things",
      'confirmed' => "Booked: $things",
      'changed' => "Changed: $things",
      'declined' => "Not this time: $things",
      'cancelled' => "Cancelled: $things",
      'member_cancelled' => "A member cancelled: $things",
      'steps_left' => "Steps left to do: $things",
    ];
    $message['subject'] = $subjects[$key] ?? "Booking: $things";
    $lines = [$things . ', ' . $when . '.'];
    if ($booking->reason) {
      $lines[] = $booking->reason;
    }
    if ($key === 'steps_left') {
      $lines[] = 'Some important steps for leaving are not ticked off. If you did them, open your booking and tick them.';
    }
    $node = $booking->id ? $this->entityTypeManager->getStorage('node')->load($booking->id) : NULL;
    if ($node instanceof NodeInterface) {
      $lines[] = $this->store->url($node);
    }
    $message['body'] = array_filter($lines);
  }

}
