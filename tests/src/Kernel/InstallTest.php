<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the module installs and uninstalls.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class InstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Installs the module, then removes it.
   */
  public function testInstallAndUninstall(): void {
    $this->installSchema('user', ['users_data']);
    $installer = $this->container->get('module_installer');

    $installer->install(['keyholder']);
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('keyholder'));

    $installer->uninstall(['keyholder']);
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('keyholder'));
  }

}
