<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installing and removing the module.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class InstallTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'office_hours'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
  }

  /**
   * Installs the module, then removes it.
   */
  public function testInstallAndUninstall(): void {
    $installer = $this->container->get('module_installer');

    $installer->install(['keyholder']);
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('keyholder'));

    $installer->uninstall(['keyholder']);
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('keyholder'));
  }

  /**
   * Bookings are private at once, before anybody rebuilds permissions.
   */
  public function testNodeAccessIsRebuiltOnInstall(): void {
    // As on a site where no module has limited node access before.
    $this->container->get('node.grant_storage')->writeDefault();
    $open = fn (): int => (int) \Drupal::database()->query("SELECT COUNT(*) FROM {node_access} WHERE realm = 'all' AND nid = 0")->fetchField();
    $this->assertSame(1, $open());

    $this->container->get('module_installer')->install(['keyholder']);
    $this->assertSame(0, $open());
    $this->assertFalse(\Drupal::service('Drupal\node\NodeAccessRebuild')->needsRebuild());
  }

  /**
   * People can use the site before the recipe adds the content types.
   */
  public function testWithoutTheFields(): void {
    $this->container->get('module_installer')->install(['keyholder']);
    $this->createUser();
    $member = $this->createUser(['access content']);
    $this->setCurrentUser($member);
    $this->assertSame([], \Drupal::entityQuery('node')->accessCheck(TRUE)->execute());
    $other = $this->createUser();
    $this->assertFalse($other->access('view label', $member));
  }

}
