<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;

/**
 * Replaces the part of Social Auth that signs people in.
 */
final class KeyholderFacebookServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    $container->getDefinition('social_auth.user_authenticator')->setClass(LinkFirstAuthenticator::class);
  }

}
