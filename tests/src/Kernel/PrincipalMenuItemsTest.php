<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The dashboard sidebar lists the main menu links the user can see.
 *
 * When the access checks remove every link of the menu, the built menu has
 * no "#items" key: the sidebar then lists no page (Redmine #72701).
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class PrincipalMenuItemsTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vactory_dashboard_menu_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    // vactory_dashboard is not enabled here (its services need many modules):
    // the sidebar helpers come from its .module file.
    require_once dirname(__DIR__, 3) . '/vactory_dashboard.module';
    $this->container->get('router.builder')->rebuild();
    $this->container->get('plugin.manager.menu.link')->rebuild();
    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
  }

  /**
   * A user who sees no link of the main menu gets an empty list.
   */
  public function testNoVisibleLink(): void {
    $this->setCurrentUser($this->createUser());

    $this->assertSame(
      ['items' => [], 'total_pages' => 1],
      get_principal_menu_items()
    );
  }

  /**
   * A user who sees the link gets it.
   */
  public function testVisibleLink(): void {
    $this->setCurrentUser($this->createUser(['administer users']));

    $pages = get_principal_menu_items();

    $this->assertSame(['People'], array_column($pages['items'], 'title'));
    $this->assertSame(2, $pages['total_pages']);
  }

}
