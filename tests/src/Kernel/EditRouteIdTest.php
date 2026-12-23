<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * The edit routes take a numeric node ID only (Redmine #73024).
 *
 * An unreplaced token in an image URL of the edit page, such as
 * [vactory:site_logo], made the browser request
 * /admin/dashboard/{bundle}/edit/[vactory:site_logo]: the route accepted it
 * and loading the node failed with a PHP warning.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class EditRouteIdTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'path_alias',
    'language',
    'locale',
    'token',
    'metatag',
    'vactory_dashboard',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      'access content',
      'access dashboard',
      'administer nodes',
      'edit any article content',
    ]));
  }

  /**
   * Paths whose ID is not a number.
   */
  public static function providerPaths(): array {
    return [
      'node edit' => ['/admin/dashboard/article/edit/[vactory:site_logo]'],
      'node translation' => ['/admin/dashboard/article/edit/logo.png/add/translation'],
      'page edit' => ['/admin/dashboard/vactory_page/edit/[vactory:site_logo]'],
    ];
  }

  /**
   * A path whose ID is not a number matches no route: 404.
   *
   * Before, the route matched and the controller loaded the node with the
   * text as ID (PHP warning "array_flip(): Can only flip string and integer
   * values"), then answered 404.
   */
  #[DataProvider('providerPaths')]
  public function testNonNumericIdIsNotFound(string $path): void {
    Node::create(['type' => 'article', 'title' => 'Article'])->save();

    try {
      $route = $this->container->get('router.no_access_checks')->match($path)['_route'];
    }
    catch (ResourceNotFoundException) {
      $route = NULL;
    }
    $this->assertNull($route, "$path matches no route.");
    $this->assertSame(404, $this->get($path)->getStatusCode());
  }

  /**
   * The router keeps matching a numeric ID.
   */
  public function testNumericIdMatches(): void {
    $router = $this->container->get('router.no_access_checks');
    $this->assertSame('vactory_dashboard.node.edit', $router->match('/admin/dashboard/article/edit/1')['_route']);
    $this->assertSame('vactory_dashboard.vactory_page.edit', $router->match('/admin/dashboard/vactory_page/edit/1')['_route']);
  }

  /**
   * Sends a GET request through the HTTP kernel.
   */
  protected function get(string $path): Response {
    $request = Request::create($path);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    return $this->container->get('http_kernel')->handle($request);
  }

}
