<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * The calls of the dashboard pages reach a route that does the job (#73053).
 *
 * The requests go through the HTTP kernel, with the session cookie and the
 * CSRF token, as the pages send them.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class DashboardCallsTest extends KernelTestBase {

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
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('locale', [
      'locales_source',
      'locales_target',
      'locales_location',
      'locale_file',
    ]);
    $this->installConfig(['system', 'filter']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
  }

  /**
   * Each path written in the templates and scripts of the module has a route.
   *
   * The media list called /api/vactory-dashboard/media/delete, which does not
   * exist. Parts computed in the browser (${...}) or by Twig ({{ ... }}) are
   * replaced by "1".
   */
  public function testWrittenPathsHaveRoutes(): void {
    $base = $this->container->get('extension.list.module')->getPath('vactory_dashboard');
    $files = array_merge(
      glob("$base/templates/{,*/,*/*/,*/*/*/}*.twig", GLOB_BRACE),
      glob("$base/assets/js/{,*/}*.js", GLOB_BRACE),
    );
    $router = $this->container->get('router.no_access_checks');
    $paths = [];
    $missing = [];
    foreach ($files as $file) {
      $content = preg_replace('@\{\{.*?\}\}@s', '1', file_get_contents($file));
      preg_match_all('@[`\'"](/api/vactory-dashboard/[^`\'"?\s]*)@', $content, $matches);
      foreach ($matches[1] as $path) {
        $path = preg_replace('@\$\{[^}]*\}@', '1', $path);
        $paths[$path] = TRUE;
        try {
          $router->match($path);
        }
        catch (MethodNotAllowedException) {
          // The route exists for another method (POST): found.
        }
        catch (ResourceNotFoundException) {
          $missing[] = basename($file) . ': ' . $path;
        }
      }
    }
    $this->assertGreaterThan(20, count($paths));
    $this->assertSame([], $missing, 'Paths without route.');
  }

  /**
   * The content type page creates a term (POST of its term modal).
   *
   * The POST reached the page of the term add form: 200, no term created.
   */
  public function testTermAddFromContentTypePage(): void {
    $this->logIn(['access dashboard', 'create terms in tags']);

    $response = $this->post('/admin/dashboard/settings/taxonomies/tags/add', [
      'name' => 'New term',
      'description' => 'Text',
      'lang' => '',
    ], $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('New term', $data['term']['name'] ?? NULL, $this->describe($response));
    $terms = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties(['name' => 'New term']);
    $this->assertCount(1, $terms);
    $term = reset($terms);
    $this->assertSame('tags', $term->bundle());
    $this->assertSame('en', $term->language()->getId(), 'Without language, the term takes the current language.');
  }

  /**
   * The term add call needs the create permission of the vocabulary.
   */
  public function testTermAddNeedsCreatePermission(): void {
    $this->logIn(['access dashboard', 'edit terms in tags']);

    $response = $this->post('/admin/dashboard/settings/taxonomies/tags/add', ['name' => 'New term'], $this->token());

    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties(['name' => 'New term']));
  }

  /**
   * Permissions that open the interface translations of the dashboard.
   */
  public static function providerTranslationPermissions(): array {
    return [
      'translate interface' => [['access dashboard', 'translate interface']],
      'administer content translation (kept)' => [['access dashboard', 'administer content translation']],
    ];
  }

  /**
   * The interface translations open with "translate interface".
   *
   * "administer content translation" (translation of content) still opens
   * them, as before.
   */
  #[DataProvider('providerTranslationPermissions')]
  public function testTranslationsPermission(array $permissions): void {
    $this->logIn($permissions);

    $this->assertSame(200, $this->send('GET', '/api/vactory-dashboard/translations')->getStatusCode());
    $response = $this->post('/api/vactory-dashboard/translations/add', [
      'source' => 'Hello',
      'translations' => ['fr' => 'Bonjour'],
    ], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * Without either permission, the interface translations are refused.
   */
  public function testTranslationsRefused(): void {
    $this->logIn(['access dashboard']);

    $this->assertSame(403, $this->send('GET', '/api/vactory-dashboard/translations')->getStatusCode());
  }

  /**
   * Logs a user in, with a session.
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

}
