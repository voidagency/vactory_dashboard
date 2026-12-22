<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Extension\Extension;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Theme\ActiveTheme;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The write routes of the dashboard require a CSRF token (Redmine #73018).
 *
 * The requests go through the HTTP kernel with the session cookie, as the
 * dashboard sends them: routing, access checks (permission and X-CSRF-Token
 * header), then the controller. The token comes from /session/token.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class WriteRoutesCsrfTest extends KernelTestBase {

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
    'block',
    'block_content',
    'path_alias',
    'language',
    'locale',
    'content_translation',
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
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('locale', [
      'locales_source',
      'locales_target',
      'locales_location',
      'locale_file',
    ]);
    $this->installConfig(['system', 'filter', 'node']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Vocabulary::create(['vid' => 'other', 'name' => 'Other'])->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
  }

  /**
   * Each write route of the module requires the X-CSRF-Token header.
   *
   * Read from the router: the routes as Drupal serves them, with the access
   * checks applied to them.
   */
  public function testEveryWriteRouteRequiresTheToken(): void {
    $file = $this->container->get('extension.list.module')->getPath('vactory_dashboard') . '/vactory_dashboard.routing.yml';
    $provider = $this->container->get('router.route_provider');
    $writeRoutes = [];
    $unprotected = [];
    foreach (Yaml::decode(file_get_contents($file)) as $name => $definition) {
      // Routes without a method are pages or reads: Drupal serves them in GET
      // and POST.
      $methods = array_map('strtoupper', $definition['methods'] ?? []);
      if (!array_diff($methods, ['GET', 'HEAD', 'OPTIONS', 'TRACE'])) {
        continue;
      }
      $writeRoutes[] = $name;
      $checks = $provider->getRouteByName($name)->getOption('_access_checks') ?? [];
      if (!in_array('access_check.header.csrf', $checks, TRUE)) {
        $unprotected[] = $name;
      }
    }
    $this->assertGreaterThan(30, count($writeRoutes));
    $this->assertSame([], $unprotected, 'Write routes without CSRF token.');
  }

  /**
   * The write routes once open to any method only accept POST.
   */
  public function testFormerAnyMethodWriteRoutesArePostOnly(): void {
    $provider = $this->container->get('router.route_provider');
    foreach (['vactory_dashboard.logout', 'vactory_dashboard.entity_queue_save'] as $name) {
      $this->assertSame(['POST'], $provider->getRouteByName($name)->getMethods(), $name);
    }
  }

  /**
   * The pages of the dashboard load the script that sends the token.
   *
   * The dashboard calls the write routes with fetch() from the pages of the
   * vactory_admin theme.
   */
  public function testDashboardPagesSendTheToken(): void {
    $library = $this->container->get('library.discovery')->getLibraryByName('vactory_dashboard', 'csrf-fetch');
    $this->assertNotFalse($library);
    $this->assertTrue($library['header'], 'The script runs before the scripts of the page.');

    $themeManager = $this->container->get('theme.manager');
    foreach (['vactory_admin' => TRUE, 'olivero' => FALSE] as $theme => $expected) {
      $themeManager->setActiveTheme(new ActiveTheme([
        'name' => $theme,
        'extension' => new Extension($this->root, 'theme', 'core/themes/olivero/olivero.info.yml'),
      ]));
      $attachments = [];
      $this->container->get('module_handler')->invoke('vactory_dashboard', 'page_attachments', [&$attachments]);
      $this->assertSame($expected, in_array('vactory_dashboard/csrf-fetch', $attachments['#attached']['library'] ?? [], TRUE), $theme);
    }
  }

  /**
   * Bulk node delete: refused without token, done with it.
   */
  public function testBulkNodeDelete(): void {
    $this->logIn(['access content', 'access content overview', 'delete any article content']);
    $node = Node::create(['type' => 'article', 'title' => 'A', 'uid' => 1]);
    $node->save();
    $body = ['nodeIds' => [$node->id()]];

    $this->assertSame(403, $this->post('/admin/dashboard/article/delete/items', $body)->getStatusCode());
    $this->assertNotNull($this->reload('node', $node->id()));

    $response = $this->post('/admin/dashboard/article/delete/items', $body, $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->reload('node', $node->id()));
  }

  /**
   * Taxonomy terms delete: refused without token, done with it.
   */
  public function testTaxonomyTermsDelete(): void {
    $this->logIn(['delete terms in tags']);
    $term = $this->createTerm('tags');

    $this->assertSame(403, $this->post('/admin/dashboard/settings/tags/delete', ['ids' => [$term->id()]])->getStatusCode());
    $this->assertNotNull($this->reload('taxonomy_term', $term->id()));

    $response = $this->post('/admin/dashboard/settings/tags/delete', ['ids' => [$term->id()]], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->reload('taxonomy_term', $term->id()));
  }

  /**
   * Without the delete permission, the terms are kept, even with a token.
   *
   * The route is open to the users who may create or edit terms of the
   * vocabulary.
   */
  public function testTaxonomyTermsDeleteNeedsDeleteAccess(): void {
    $this->logIn(['create terms in tags', 'edit terms in tags']);
    $term = $this->createTerm('tags');

    $response = $this->post('/admin/dashboard/settings/tags/delete', ['ids' => [$term->id()]], $this->token());

    $this->assertSame(403, $response->getStatusCode());
    $this->assertNotNull($this->reload('taxonomy_term', $term->id()));
  }

  /**
   * Taxonomy term edit: refused without token, done with it.
   */
  public function testTaxonomyTermEdit(): void {
    $this->logIn(['edit terms in tags']);
    $term = $this->createTerm('tags');
    $body = ['id' => $term->id(), 'name' => 'Renamed', 'description' => ''];

    $this->assertSame(403, $this->send('PUT', '/admin/dashboard/settings/taxonomies/tags/edit', $body)->getStatusCode());
    $this->assertSame('Old', $this->reload('taxonomy_term', $term->id())->label());

    $response = $this->send('PUT', '/admin/dashboard/settings/taxonomies/tags/edit', $body, $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Renamed', $this->reload('taxonomy_term', $term->id())->label());
  }

  /**
   * Term edit: only a term of the vocabulary of the route, with update access.
   */
  public function testTaxonomyTermEditChecksVocabularyAndAccess(): void {
    $this->logIn(['create terms in tags', 'edit terms in tags']);
    $other = $this->createTerm('other');

    $response = $this->send('PUT', '/admin/dashboard/settings/taxonomies/tags/edit', [
      'id' => $other->id(),
      'name' => 'Renamed',
    ], $this->token());

    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame('Old', $this->reload('taxonomy_term', $other->id())->label());

    $this->logIn(['create terms in tags']);
    $term = $this->createTerm('tags');
    $response = $this->send('PUT', '/admin/dashboard/settings/taxonomies/tags/edit', [
      'id' => $term->id(),
      'name' => 'Renamed',
    ], $this->token());

    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame('Old', $this->reload('taxonomy_term', $term->id())->label());
  }

  /**
   * Interface translation delete: refused without token, done with it.
   */
  public function testTranslationDelete(): void {
    $this->logIn(['administer content translation']);
    $database = $this->container->get('database');
    $database->insert('locales_source')->fields(['source' => 'Hello', 'context' => ''])->execute();
    $count = fn() => (int) $database->select('locales_source')->condition('source', 'Hello')->countQuery()->execute()->fetchField();
    $body = ['source' => 'Hello', 'context' => ''];

    $this->assertSame(403, $this->post('/api/vactory-dashboard/translations/delete', $body)->getStatusCode());
    $this->assertSame(1, $count());

    $response = $this->post('/api/vactory-dashboard/translations/delete', $body, $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(0, $count());
  }

  /**
   * Content block delete: refused without token, done with it.
   */
  public function testContentBlockDelete(): void {
    $this->logIn(['administer block content']);
    $block = BlockContent::create(['type' => 'basic', 'info' => 'Block']);
    $block->save();

    $this->assertSame(403, $this->post('/api/vactory-dashboard/content-blocks/delete', ['ids' => [$block->id()]])->getStatusCode());
    $this->assertNotNull($this->reload('block_content', $block->id()));

    $response = $this->post('/api/vactory-dashboard/content-blocks/delete', ['ids' => [$block->id()]], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->reload('block_content', $block->id()));
  }

  /**
   * Logout: a GET or a POST without token keeps the user logged in.
   */
  public function testLogout(): void {
    $this->logIn(['access dashboard']);
    $currentUser = $this->container->get('current_user');

    $this->assertSame(405, $this->send('GET', '/api/vactory-dashboard/logout')->getStatusCode());
    $this->assertSame(403, $this->post('/api/vactory-dashboard/logout', [])->getStatusCode());
    $this->assertTrue($currentUser->isAuthenticated(), 'The user is still logged in.');

    $response = $this->post('/api/vactory-dashboard/logout', [], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    // The session itself is not destroyed on the command line.
    $this->assertTrue($currentUser->isAnonymous(), 'The user is logged out.');
  }

  /**
   * Logs a new user in: the session holds its id, as after a login.
   *
   * @param string[] $permissions
   *   The permissions of the user.
   *
   * @return \Drupal\Core\Session\AccountInterface
   *   The user.
   */
  protected function logIn(array $permissions): AccountInterface {
    $account = $this->createUser($permissions);
    $this->setCurrentUser($account);
    $session = $this->container->get('request_stack')->getSession();
    if (!$session->isStarted()) {
      $session->start();
    }
    $session->set('uid', $account->id());
    return $account;
  }

  /**
   * Returns the CSRF token of the session, from /session/token.
   */
  protected function token(): string {
    $response = $this->send('GET', '/session/token');
    $this->assertSame(200, $response->getStatusCode());
    return (string) $response->getContent();
  }

  /**
   * Sends a JSON POST request.
   */
  protected function post(string $uri, array $body, ?string $token = NULL): Response {
    return $this->send('POST', $uri, $body, $token);
  }

  /**
   * Sends a request through the HTTP kernel, with the session cookie.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $uri
   *   The path.
   * @param array|null $body
   *   The JSON body, if any.
   * @param string|null $token
   *   The X-CSRF-Token header, if any.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  protected function send(string $method, string $uri, ?array $body = NULL, ?string $token = NULL): Response {
    $request = Request::create($uri, $method, [], [], [], [], $body === NULL ? NULL : json_encode($body));
    $request->headers->set('Content-Type', 'application/json');
    if ($token !== NULL) {
      $request->headers->set('X-CSRF-Token', $token);
    }
    $session = $this->container->get('request_stack')->getSession();
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, $session->getId());
    $request->setSession($session);
    // The error page of a previous request gives the router a request context
    // in GET: give it back the context of the container, as a new request of
    // a site has.
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Describes a response for an assertion message: its title or its body.
   */
  protected function describe(Response $response): string {
    $content = (string) $response->getContent();
    return preg_match('@<title>(.*?)</title>@s', $content, $match) ? $match[1] : substr($content, 0, 500);
  }

  /**
   * Creates a term named "Old".
   */
  protected function createTerm(string $vid): Term {
    $term = Term::create(['vid' => $vid, 'name' => 'Old']);
    $term->save();
    return $term;
  }

  /**
   * Loads an entity again from the database.
   */
  protected function reload(string $entityType, int|string $id): ?object {
    $storage = $this->container->get('entity_type.manager')->getStorage($entityType);
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

}
