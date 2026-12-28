<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Permissions given to the webmaster role by the module (Redmine #73563).
 *
 * The user pages of the dashboard have their own permission, "manage
 * dashboard users": the webmaster role no longer receives "administer users",
 * which also gives the user forms of the core for every account.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class WebmasterPermissionsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
  }

  /**
   * The installation gives the dashboard permission, not "administer users".
   */
  public function testInstallDoesNotGrantAdministerUsers(): void {
    Role::create(['id' => 'webmaster', 'label' => 'Webmaster'])->save();

    $this->container->get('module_installer')->install(['vactory_dashboard']);

    $role = Role::load('webmaster');
    $this->assertTrue($role->hasPermission('access dashboard'));
    $this->assertTrue($role->hasPermission('manage dashboard users'));
    $this->assertFalse($role->hasPermission('administer users'));
  }

  /**
   * The update removes "administer users" and gives the new permission.
   */
  public function testUpdateRemovesAdministerUsers(): void {
    $this->container->get('module_installer')->install(['vactory_dashboard']);
    Role::create(['id' => 'webmaster', 'label' => 'Webmaster'])
      ->grantPermission('administer users')
      ->grantPermission('access dashboard')
      ->save();
    $this->container->get('module_handler')->loadInclude('vactory_dashboard', 'install');

    $message = (string) vactory_dashboard_update_9973();

    $role = Role::load('webmaster');
    $this->assertFalse($role->hasPermission('administer users'));
    $this->assertTrue($role->hasPermission('manage dashboard users'));
    $this->assertTrue($role->hasPermission('access dashboard'));
    $this->assertStringContainsString('no longer has "administer users"', $message);

    // A second run changes nothing and says so.
    $message = (string) vactory_dashboard_update_9973();
    $this->assertStringContainsString('did not have "administer users"', $message);
    $this->assertTrue(Role::load('webmaster')->hasPermission('manage dashboard users'));
  }

  /**
   * Without webmaster role, the update does nothing.
   */
  public function testUpdateWithoutWebmasterRole(): void {
    $this->container->get('module_installer')->install(['vactory_dashboard']);
    $this->container->get('module_handler')->loadInclude('vactory_dashboard', 'install');

    $this->assertStringContainsString('nothing to do', (string) vactory_dashboard_update_9973());
    $this->assertNull(Role::load('webmaster'));
  }

}
