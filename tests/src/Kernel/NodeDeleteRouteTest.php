<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The node delete route of the dashboard (Redmine #72459).
 *
 * The requests go through the HTTP kernel: routing, access checks (bundle
 * access and CSRF token), then the controller.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class NodeDeleteRouteTest extends KernelTestBase {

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
    'workflows',
    'content_moderation',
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
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('content_moderation_state');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
    // The session holds the CSRF token seed: start it before the tokens are
    // built, as the session of a logged-in user is.
    $this->container->get('request_stack')->getSession()->start();
  }

  /**
   * A GET without token deletes nothing.
   */
  public function testWithoutTokenDeletesNothing(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content overview', 'delete any article content']));
    $node = $this->createNode('article');

    $response = $this->get("/admin/dashboard/article/delete/{$node->id()}");

    $this->assertSame(403, $response->getStatusCode());
    $this->assertNodeExists($node);
  }

  /**
   * A GET with a token of another path deletes nothing.
   */
  public function testTokenOfAnotherPathDeletesNothing(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content overview', 'delete any article content']));
    $node = $this->createNode('article');
    $other = $this->createNode('article');
    $token = $this->container->get('csrf_token')->get("admin/dashboard/article/delete/{$other->id()}");

    $response = $this->get("/admin/dashboard/article/delete/{$node->id()}", ['token' => $token]);

    $this->assertSame(403, $response->getStatusCode());
    $this->assertNodeExists($node);
  }

  /**
   * The link built for the route carries the token and deletes the node.
   */
  public function testLinkDeletesNode(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content overview', 'delete any article content']));
    $node = $this->createNode('article');

    $response = $this->get($this->deleteUrl('article', $node));

    $this->assertSame(302, $response->getStatusCode());
    $this->assertNull($this->reloadNode($node));
  }

  /**
   * With "delete own", the user deletes an own node.
   */
  public function testDeleteOwnDeletesOwnNode(): void {
    $account = $this->createUser(['access content', 'access content overview', 'delete own article content']);
    $this->setCurrentUser($account);
    $node = $this->createNode('article', (int) $account->id());

    $response = $this->get($this->deleteUrl('article', $node));

    $this->assertSame(302, $response->getStatusCode());
    $this->assertNull($this->reloadNode($node));
  }

  /**
   * With "delete own", the node of another user is kept.
   */
  public function testDeleteOwnKeepsOtherUsersNode(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content overview', 'delete own article content']));
    $node = $this->createNode('article');

    $response = $this->get($this->deleteUrl('article', $node));

    $this->assertSame(400, $response->getStatusCode());
    $this->assertNodeExists($node);
  }

  /**
   * A node of another bundle than the route's is not deleted.
   */
  public function testNodeOfAnotherBundleIsKept(): void {
    $this->setCurrentUser($this->createUser(['access content', 'access content overview', 'delete any article content']));
    $node = $this->createNode('page');
    // The listing of a bundle only links its own nodes: the token is built
    // here, as for a link of the session.
    $path = "admin/dashboard/article/delete/{$node->id()}";
    $token = $this->container->get('csrf_token')->get($path);

    $response = $this->get("/$path", ['token' => $token]);

    $this->assertSame(400, $response->getStatusCode());
    $this->assertNodeExists($node);
  }

  /**
   * Sends a GET request through the HTTP kernel.
   *
   * @param string $uri
   *   The path, with its query string if any.
   * @param array $query
   *   Query parameters.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  protected function get(string $uri, array $query = []): Response {
    $request = Request::create($uri, 'GET', $query);
    $request->setSession($this->container->get('request_stack')->getSession());
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Returns the delete link of the node, from the content listing.
   *
   * The content listing of the dashboard (JSON) gives the delete link of each
   * node.
   */
  protected function deleteUrl(string $bundle, NodeInterface $node): string {
    $response = $this->get("/api/vactory-dashboard/content-types/$bundle");
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $rows = json_decode($response->getContent(), TRUE)['data'];
    $urls = array_column($rows, 'delete_url', 'id');
    $this->assertArrayHasKey($node->id(), $urls, 'The listing gives the node.');
    return $urls[$node->id()];
  }

  /**
   * Creates a node.
   */
  protected function createNode(string $bundle, int $uid = 1): NodeInterface {
    $node = Node::create([
      'type' => $bundle,
      'title' => $this->randomMachineName(),
      'uid' => $uid,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Loads the node again from the database.
   */
  protected function reloadNode(NodeInterface $node): ?NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->load($node->id());
  }

  /**
   * Asserts that the node still exists.
   */
  protected function assertNodeExists(NodeInterface $node): void {
    $this->assertNotNull($this->reloadNode($node), 'The node is not deleted.');
  }

}
