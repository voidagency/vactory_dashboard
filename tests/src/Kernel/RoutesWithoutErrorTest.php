<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard routes that failed with a 500 (Redmine #72461).
 *
 * The requests go through the HTTP kernel, on a site without
 * content_moderation.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class RoutesWithoutErrorTest extends KernelTestBase {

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
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      'access content',
      'access content overview',
      'access dashboard',
      'create article content',
      'edit any article content',
    ]));
  }

  /**
   * The content search without "q" returns an empty list.
   */
  public function testContentSearchWithoutQuery(): void {
    $response = $this->get('/api/vactory-dashboard/content-search');

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], json_decode($response->getContent(), TRUE));
  }

  /**
   * The content search without bundle returns JSON.
   */
  public function testContentSearchWithoutBundleReturnsJson(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Found']);
    $node->save();

    $response = $this->get('/api/vactory-dashboard/content-search', ['q' => '/node/' . $node->id()]);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([(string) $node->id()], array_map('strval', array_column(json_decode($response->getContent(), TRUE), 'id')));
  }

  /**
   * The content search of a bundle still works.
   */
  public function testContentSearchOfBundle(): void {
    Node::create(['type' => 'article', 'title' => 'Found here'])->save();

    $response = $this->get('/api/vactory-dashboard/content-search', ['q' => 'Found', 'bundle' => 'article']);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['Found here'], array_column(json_decode($response->getContent(), TRUE), 'title'));
  }

  /**
   * The cross content search without "q" lists the bundle's latest nodes.
   *
   * A missing "q" is an empty query, as the field sends before typing.
   */
  public function testCrossContentSearchWithoutQuery(): void {
    Node::create(['type' => 'article', 'title' => 'Latest', 'status' => 1])->save();

    $response = $this->get('/api/vactory-dashboard/cross-content-search', ['bundle' => 'article']);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['Latest'], array_column(json_decode($response->getContent(), TRUE), 'title'));
  }

  /**
   * The cross content search without bundle returns an empty list.
   */
  public function testCrossContentSearchWithoutBundle(): void {
    $response = $this->get('/api/vactory-dashboard/cross-content-search', ['q' => 'x']);

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([], json_decode($response->getContent(), TRUE));
  }

  /**
   * The vocabularies selected for a content type are returned as JSON.
   */
  public function testReferencedTaxonomies(): void {
    $this->config('vactory_dashboard.advanced.content_types')
      ->set('taxonomy_selections', ['article' => ['tags']])
      ->save();

    $response = $this->get('/api/dashboard/content-type/article/taxonomies');

    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame([['id' => 'tags', 'label' => 'Tags']], json_decode($response->getContent(), TRUE));
  }

  /**
   * The content listing works without content_moderation.
   */
  public function testContentTypeDataWithoutModeration(): void {
    Node::create(['type' => 'article', 'title' => 'Listed'])->save();

    $response = $this->get('/api/vactory-dashboard/content-types/article');

    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $data = json_decode($response->getContent(), TRUE)['data'];
    $this->assertSame(['Listed'], array_column($data, 'title'));
    $this->assertFalse($data[0]['moderation']['enabled']);
  }

  /**
   * Without content_moderation, no node is moderated.
   *
   * The add and edit pages of a node use these data.
   */
  public function testModerationDataWithoutModeration(): void {
    $node_service = $this->container->get('vactory_dashboard.node_service');
    $node = Node::create(['type' => 'article', 'title' => 'Edited']);

    $this->assertFalse($node_service->getModerationData($node)['enabled']);
    $this->assertFalse($node_service->getModerationStateInfo($node)['enabled']);
  }

  /**
   * Sends a GET request through the HTTP kernel.
   */
  protected function get(string $path, array $query = []): Response {
    $request = Request::create($path, 'GET', $query);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    return $this->container->get('http_kernel')->handle($request);
  }

}
