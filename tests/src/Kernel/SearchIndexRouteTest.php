<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The JSON:API route of the search index of the dashboard.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class SearchIndexRouteTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'jsonapi',
    'jsonapi_resources',
    'jsonapi_search_api',
    'path_alias',
    'search_api',
    'search_api_db',
    'serialization',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['search_api', 'jsonapi']);
    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    Server::create([
      'id' => 'test',
      'name' => 'Test',
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default'],
    ])->save();
    foreach (['vactory_dashboard_search', 'site_search'] as $id) {
      Index::create([
        'id' => $id,
        'name' => $id,
        'server' => 'test',
        'status' => TRUE,
        'datasource_settings' => ['entity:user' => []],
        'tracker_settings' => ['default' => []],
      ])->save();
    }
  }

  /**
   * Without the dashboard, jsonapi_search_api serves every index.
   */
  public function testWithoutDashboard(): void {
    $this->assertSame(200, $this->get('vactory_dashboard_search', new AnonymousUserSession()));
    $this->assertSame(200, $this->get('site_search', new AnonymousUserSession()));
  }

  /**
   * With it, its index is closed to everyone and the other one stays open.
   */
  public function testWithDashboard(): void {
    $member = $this->createUser();
    $this->enableModules([
      'language',
      'locale',
      'metatag',
      'node',
      'taxonomy',
      'text',
      'token',
      'vactory_dashboard',
    ]);
    $accounts = [
      'Visitor' => new AnonymousUserSession(),
      'Member' => $member,
      'Administrator' => User::load(1),
    ];
    foreach ($accounts as $who => $account) {
      $this->assertSame(403, $this->get('vactory_dashboard_search', $account), "$who on the index of the dashboard");
      $this->assertSame(200, $this->get('site_search', $account), "$who on another index");
    }
  }

  /**
   * Requests an index by JSON:API as an account and returns the status.
   */
  private function get(string $index, AccountInterface $account): int {
    $this->container->get('router.builder')->rebuild();
    $this->container->get('current_user')->setAccount($account);
    $request = Request::create("/jsonapi/index/$index", 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    return $this->container->get('http_kernel')->handle($request)->getStatusCode();
  }

}
