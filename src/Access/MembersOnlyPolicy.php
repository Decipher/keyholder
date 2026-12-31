<?php

declare(strict_types=1);

namespace Drupal\keyholder\Access;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Session\AccessPolicyBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\CalculatedPermissionsItem;
use Drupal\Core\Session\RefinableCalculatedPermissionsInterface;

/**
 * Hides everything from visitors on a site that is for members only.
 *
 * This takes the permissions away as Drupal works them out. The role itself
 * does not change, so another recipe cannot open the site again by granting
 * them, and turning the setting off puts everything back.
 */
final class MembersOnlyPolicy extends AccessPolicyBase {

  /**
   * What a visitor loses.
   */
  private const array HIDDEN = [
    'access content',
    'access user profiles',
    'view media',
  ];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function alterPermissions(AccountInterface $account, string $scope, RefinableCalculatedPermissionsInterface $calculated_permissions): void {
    if (!$account->isAnonymous()) {
      return;
    }
    $settings = $this->configFactory->get('keyholder.settings');
    $calculated_permissions->addCacheableDependency($settings);
    if (!$settings->get('members_only')) {
      return;
    }
    foreach ($calculated_permissions->getItemsByScope($scope) as $item) {
      $left = array_values(array_diff($item->getPermissions(), self::HIDDEN));
      $calculated_permissions->addItem(new CalculatedPermissionsItem($left, $item->isAdmin(), $scope, $item->getIdentifier()), TRUE);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getPersistentCacheContexts(): array {
    return ['user.roles:anonymous'];
  }

}
