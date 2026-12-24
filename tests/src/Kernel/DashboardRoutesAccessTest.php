<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\UserSession;
use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\KernelUploadFileSystem;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Access to the API and helper routes of the dashboard (Redmine #73371).
 *
 * The requests go through the HTTP kernel with the session cookie: routing,
 * access checks, then the controller. The anonymous and authenticated roles
 * have "access content" only.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class DashboardRoutesAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'filter',
    'image',
    'media',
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
    'twig_tweak',
    'vactory_dashboard',
  ];

  /**
   * Permissions of the anonymous role of vactory_starter_kit, and more.
   *
   * From config/install/user.role.anonymous.yml of the profile, plus
   * "access sitemap".
   */
  protected const READ_PERMISSIONS = [
    'access comments',
    'access content',
    'access sitemap',
    'display eu cookie compliance popup',
    'post comments',
    'view files',
    'view media',
  ];

  /**
   * The node of the tests.
   */
  protected NodeInterface $node;

  /**
   * Temporary files created by the test.
   *
   * @var string[]
   */
  protected array $tempFiles = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The uploads of the test are not real HTTP uploads.
    $container->getDefinition('file_system')->setClass(KernelUploadFileSystem::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('block_content');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'filter', 'node', 'vactory_dashboard']);
    user_role_grant_permissions(RoleInterface::ANONYMOUS_ID, ['access content']);
    user_role_grant_permissions(RoleInterface::AUTHENTICATED_ID, ['access content']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_vactory_meta_tags',
      'entity_type' => 'node',
      'type' => 'metatag',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_meta_tags',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();

    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
    $this->node = Node::create(['type' => 'article', 'title' => 'Article', 'uid' => 1]);
    $this->node->save();
    // The routes below use node 1.
    $this->assertSame(1, (int) $this->node->id());
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->tempFiles as $path) {
      @unlink($path);
    }
    parent::tearDown();
  }

  /**
   * The routes of the dashboard API and helpers.
   *
   * @return array
   *   Method, path and expected status code for a dashboard user (NULL: the
   *   route access only is checked, the controller needs other modules).
   */
  public static function routes(): array {
    return [
      'module_exist' => ['GET', '/api/vactory-dashboard/module-exist/node', 200],
      'main_menu' => ['GET', '/api/vactory-dashboard/menu', 200],
      'content_types_menu' => ['GET', '/api/vactory-dashboard/content-types-menu', 200],
      'files.data' => ['GET', '/api/vactory-dashboard/files', 200],
      'files.upload' => ['POST', '/api/vactory-dashboard/files/upload', 400],
      'node.translate' => ['GET', '/admin/dashboard/article/edit/1/add/translation', 302],
      'content_search' => ['GET', '/api/vactory-dashboard/content-search', 200],
      'cross_content_search' => ['GET', '/api/vactory-dashboard/cross-content-search', 200],
      'global_search' => ['GET', '/api/vactory-dashboard/global-search?q=/node/1', 200],
      'export' => ['GET', '/api/vactory-dashboard/export/unknown', NULL],
      'metatag.edit' => ['POST', '/api/vactory-dashboard/metatag/edit', 200],
      'ckeditor_field' => ['GET', '/vactory-dashboard/ckeditor-field', 200],
      'banner_blocks' => ['GET', '/admin/dashboard/banner-blocks', 200],
      'banner_blocks.api' => ['GET', '/api/dashboard/banner-blocks', 200],
    ];
  }

  /**
   * A user with "access content" only gets a 403.
   */
  #[DataProvider('routes')]
  public function testWithoutDashboardPermissionIsDenied(string $method, string $path): void {
    $response = $this->send($method, $path, $method === 'POST' ? [] : NULL, $this->anonymousToken());

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * A user with "access dashboard" reaches the routes.
   *
   * The node translation route also needs a permission on the content type,
   * as the other node pages of the dashboard.
   */
  #[DataProvider('routes')]
  public function testDashboardUserIsAllowed(string $method, string $path, ?int $expected): void {
    $account = $this->logIn(['access dashboard', 'edit any article content']);

    if ($expected === NULL) {
      $this->assertTrue(Url::fromUserInput($path)->access($account));
      return;
    }
    $token = $method === 'POST' ? $this->token() : NULL;
    $response = $this->send($method, $path, $method === 'POST' ? [] : NULL, $token);

    $this->assertSame($expected, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * The node translation route needs a permission on the content type.
   */
  public function testNodeTranslationNeedsBundlePermission(): void {
    $this->logIn(['access dashboard']);

    $response = $this->send('GET', '/admin/dashboard/article/edit/1/add/translation');

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * The node translation route also needs the dashboard permission.
   */
  public function testNodeTranslationNeedsDashboardPermission(): void {
    $this->logIn(['edit any article content']);

    $response = $this->send('GET', '/admin/dashboard/article/edit/1/add/translation');

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * No route of the module is open to a role with read permissions only.
   *
   * Every route, read from the route provider, with valid parameters: the
   * permissions of the anonymous role of the vactory_starter_kit profile,
   * plus "access content" and "access sitemap", give access to none.
   */
  public function testNoRouteOpenWithReadPermissions(): void {
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    BlockContent::create(['type' => 'basic', 'info' => 'Block'])->save();
    // An account of the anonymous role with these permissions: some come
    // from modules not enabled here and cannot be granted to a role.
    $account = new class(self::READ_PERMISSIONS) extends UserSession {

      public function __construct(protected array $permissions) {
        parent::__construct(['uid' => 0, 'roles' => [RoleInterface::ANONYMOUS_ID]]);
      }

      /**
       * {@inheritdoc}
       */
      public function hasPermission(string $permission): bool {
        return in_array($permission, $this->permissions, TRUE);
      }

    };
    $parameters = [
      'block_content_type' => 'basic',
      'block_content' => 1,
      'bundle' => 'article',
      'export_key' => 'unknown',
      'id' => 1,
      'media_id' => 1,
      'module_name' => 'node',
      'nid' => 1,
      'queue_name' => 'unknown',
      'submission_id' => 1,
      'tid' => 1,
      'type_id' => 'image',
      'vid' => 'tags',
      'webform_id' => 'unknown',
    ];

    $open = [];
    $routes = $this->container->get('router.route_provider')->getAllRoutes();
    foreach ($routes as $name => $route) {
      if (!str_starts_with($name, 'vactory_dashboard.')) {
        continue;
      }
      $variables = $route->compile()->getPathVariables();
      $url = Url::fromRoute($name, array_intersect_key($parameters, array_flip($variables)));
      if ($url->access($account)) {
        $open[] = $name;
      }
    }
    $this->assertGreaterThan(100, iterator_count($routes));
    $this->assertSame([], $open);
  }

  /**
   * Without the dashboard permission, the upload stores nothing.
   *
   * Sent with a valid X-CSRF-Token: the route permission is what refuses the
   * request (the header check only applies to authenticated users).
   */
  public function testUploadWithoutDashboardPermission(): void {
    $response = $this->send('POST', '/api/vactory-dashboard/files/upload', NULL, $this->anonymousToken(), $this->pngFile());

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(0, $this->fileCount());
  }

  /**
   * A dashboard user uploads a file.
   */
  public function testDashboardUserUploadsFile(): void {
    $this->logIn(['access dashboard']);

    $response = $this->send('POST', '/api/vactory-dashboard/files/upload', NULL, $this->token(), $this->pngFile());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(1, $this->fileCount());
  }

  /**
   * Without the dashboard permission, no metatag changes.
   */
  public function testMetatagEditWithoutDashboardPermission(): void {
    $response = $this->send('POST', '/api/vactory-dashboard/metatag/edit', $this->metatagChanges(), $this->anonymousToken());

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('', $this->metatags());
  }

  /**
   * The metatag bulk update skips the nodes the user may not update.
   */
  public function testMetatagEditWithoutUpdateAccessChangesNothing(): void {
    $this->logIn(['access dashboard', 'access content']);

    $response = $this->send('POST', '/api/vactory-dashboard/metatag/edit', $this->metatagChanges(), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(0, json_decode($response->getContent(), TRUE)['updated']);
    $this->assertSame('', $this->metatags());
  }

  /**
   * The metatag bulk update changes the nodes the user may update.
   */
  public function testMetatagEditWithUpdateAccessChangesNode(): void {
    $this->logIn(['access dashboard', 'access content', 'edit any article content']);

    $response = $this->send('POST', '/api/vactory-dashboard/metatag/edit', $this->metatagChanges(), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(1, json_decode($response->getContent(), TRUE)['updated']);
    $this->assertSame(['title' => 'New title'], metatag_data_decode($this->metatags()));
  }

  /**
   * A node id that is not a number is skipped.
   *
   * @param mixed $id
   *   The id sent for the node.
   */
  #[DataProvider('invalidNodeIds')]
  public function testMetatagEditSkipsInvalidNodeId(mixed $id): void {
    $this->logIn(['access dashboard', 'access content', 'edit any article content']);
    $changes = ['changes' => [['id' => $id, 'metatags' => ['title' => ['raw' => 'New title']]]]];

    $response = $this->send('POST', '/api/vactory-dashboard/metatag/edit', $changes, $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(0, json_decode($response->getContent(), TRUE)['updated']);
    $this->assertSame('', $this->metatags());
  }

  /**
   * Node ids that are not a number.
   */
  public static function invalidNodeIds(): array {
    return [
      'list' => [[1]],
      'object' => [['id' => 1]],
      'text' => ['one'],
    ];
  }

  /**
   * The metatags go to the latest revision, the one the edit page shows.
   */
  public function testMetatagEditWritesLatestRevision(): void {
    $this->node->setNewRevision();
    $this->node->isDefaultRevision(FALSE);
    $this->node->setTitle('Draft');
    $this->node->save();
    $this->logIn(['access dashboard', 'access content', 'edit any article content']);

    $response = $this->send('POST', '/api/vactory-dashboard/metatag/edit', $this->metatagChanges(), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $latest = $storage->loadRevision($storage->getLatestRevisionId(1));
    $this->assertSame('Draft', $latest->label());
    $this->assertFalse($latest->isDefaultRevision());
    $this->assertSame(['title' => 'New title'], metatag_data_decode((string) $latest->get('field_vactory_meta_tags')->value));
  }

  /**
   * The search by path finds the nodes the user may view.
   */
  public function testSearchByPathFindsViewableNode(): void {
    $this->logIn(['access dashboard', 'access content']);

    $response = $this->send('GET', '/api/vactory-dashboard/global-search?q=/node/1');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(['Article'], array_column(json_decode($response->getContent(), TRUE)['results'], 'label'));
  }

  /**
   * The search by path does not give a node the user may not view.
   */
  public function testSearchByPathSkipsNodeNotViewable(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Unpublished', 'uid' => 1, 'status' => 0]);
    $node->save();
    $this->logIn(['access dashboard', 'access content']);

    $response = $this->send('GET', "/api/vactory-dashboard/global-search?q=/node/{$node->id()}");

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame([], json_decode($response->getContent(), TRUE)['results']);
  }

  /**
   * The body of a metatag bulk update of node 1.
   */
  protected function metatagChanges(): array {
    return [
      'changes' => [
        ['id' => 1, 'metatags' => ['title' => ['raw' => 'New title']]],
      ],
    ];
  }

  /**
   * The stored metatags of node 1, empty string when none.
   */
  protected function metatags(): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([1]);
    return (string) $storage->load(1)->get('field_vactory_meta_tags')->value;
  }

  /**
   * The number of managed files.
   */
  protected function fileCount(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('file')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * A PNG file to upload.
   */
  protected function pngFile(): UploadedFile {
    $path = tempnam(sys_get_temp_dir(), 'vd') . '.png';
    $this->tempFiles[] = $path;
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
    return new UploadedFile($path, 'image.png', 'image/png', NULL, TRUE);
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
    $this->session()->set('uid', $account->id());
    return $account;
  }

  /**
   * Returns the CSRF token of an anonymous session, from /session/token.
   */
  protected function anonymousToken(): string {
    $this->assertTrue($this->container->get('current_user')->isAnonymous());
    return $this->token();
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
   * Returns the started session of the test.
   */
  protected function session() {
    $session = $this->container->get('request_stack')->getSession();
    if (!$session->isStarted()) {
      $session->start();
    }
    return $session;
  }

  /**
   * Sends a request through the HTTP kernel, with the session cookie.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $uri
   *   The path, with its query.
   * @param array|null $body
   *   The JSON body, if any.
   * @param string|null $token
   *   The X-CSRF-Token header, if any.
   * @param \Symfony\Component\HttpFoundation\File\UploadedFile|null $file
   *   The uploaded file, sent as "file", if any.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  protected function send(string $method, string $uri, ?array $body = NULL, ?string $token = NULL, ?UploadedFile $file = NULL): Response {
    $files = $file ? ['file' => $file] : [];
    $request = Request::create($uri, $method, [], [], $files, [], $body === NULL ? NULL : json_encode($body));
    if ($body !== NULL) {
      $request->headers->set('Content-Type', 'application/json');
    }
    if ($token !== NULL) {
      $request->headers->set('X-CSRF-Token', $token);
    }
    $session = $this->session();
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, $session->getId());
    $request->setSession($session);
    // The error page of a previous request gives the router a request context
    // in GET: give it back the context of the container.
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Describes a response for an assertion message: its title or its body.
   */
  protected function describe(Response $response): string {
    $content = (string) $response->getContent();
    return $response->getStatusCode() . ' ' . (preg_match('@<title>(.*?)</title>@s', $content, $match) ? $match[1] : substr($content, 0, 500));
  }

}
