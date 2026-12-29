<?php

declare(strict_types=1);

namespace Drupal\keyholder\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\OrderAfter;
use Drupal\node\NodeAccessRebuild;

/**
 * Closes bookings to everyone else as soon as the module is installed.
 *
 * Kept apart from BookingHooks, which node access itself calls.
 */
final readonly class InstallHooks {

  public function __construct(
    private NodeAccessRebuild $nodeAccessRebuild,
  ) {}

  /**
   * Rebuilds node access, after core flags that it is due.
   *
   * Until then a default record lets everyone view every node, so bookings
   * would be public until an administrator ran the rebuild.
   */
  #[Hook('modules_installed', order: new OrderAfter(modules: ['node']))]
  public function modulesInstalled(array $modules): void {
    if (in_array('keyholder', $modules, TRUE)) {
      $this->nodeAccessRebuild->rebuild();
    }
  }

}
