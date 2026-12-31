<?php

declare(strict_types=1);

namespace Drupal\keyholder\EventSubscriber;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Forgets the pages visitors were given when the site opens or closes.
 */
final readonly class MembersOnlySubscriber implements EventSubscriberInterface {

  public function __construct(
    private CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  /**
   * Clears what depends on a visitor's permissions.
   *
   * Core gives this tag to every page it keeps for visitors.
   */
  public function onSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === 'keyholder.settings' && $event->isChanged('members_only')) {
      $this->cacheTagsInvalidator->invalidateTags(['config:user.role.anonymous']);
    }
  }

}
