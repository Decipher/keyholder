<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\keyholder_facebook_test\PretendFacebook;

/**
 * Puts the stand-in where Facebook was.
 */
final class FacebookTestHooks {

  /**
   * Implements hook_social_api_network_info_alter().
   */
  #[Hook('social_api_network_info_alter')]
  public function networks(array &$networks): void {
    $networks['social_auth_facebook']['class'] = PretendFacebook::class;
  }

}
