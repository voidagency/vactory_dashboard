<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The interface translation add route validates its input (#73147).
 *
 * A request without "source" (or with a source that is not a string, or
 * translations that are not strings keyed by language code) failed with an
 * error 500 (undefined key, then an insert of NULL); it gets a 400 now, and
 * nothing is written.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class TranslationAddTest extends KernelTestBase {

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
    $this->installEntitySchema('path_alias');
    $this->installSchema('locale', [
      'locales_source',
      'locales_target',
      'locales_location',
      'locale_file',
    ]);
    $this->installConfig(['system', 'filter']);
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
  }

  /**
   * A request with a source and translations adds them.
   */
  public function testAdd(): void {
    $this->logIn(['access dashboard', 'translate interface', 'administer content translation']);
    $response = $this->post('/api/vactory-dashboard/translations/add', [
      'source' => 'Hello',
      'translations' => ['fr' => 'Bonjour'],
    ], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));

    $database = $this->container->get('database');
    $lid = $database->select('locales_source', 'ls')->fields('ls', ['lid'])->condition('source', 'Hello')->execute()->fetchField();
    $this->assertNotFalse($lid);
    $translation = $database->select('locales_target', 'lt')->fields('lt', ['translation'])->condition('lid', $lid)->condition('language', 'fr')->execute()->fetchField();
    $this->assertSame('Bonjour', $translation);
  }

  /**
   * An invalid request gets a 400, and nothing is written.
   */
  #[DataProvider('invalidBodies')]
  public function testInvalidInput(?array $body): void {
    $this->logIn(['access dashboard', 'translate interface', 'administer content translation']);
    $response = $this->send('POST', '/api/vactory-dashboard/translations/add', $body, $this->token());
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertStringContainsString('Invalid input', (string) $response->getContent());

    $database = $this->container->get('database');
    $this->assertSame(0, (int) $database->select('locales_source')->countQuery()->execute()->fetchField());
    $this->assertSame(0, (int) $database->select('locales_target')->countQuery()->execute()->fetchField());
  }

  /**
   * Bodies the route refuses.
   */
  public static function invalidBodies(): array {
    return [
      'no source' => [['translations' => ['fr' => 'Bonjour']]],
      'empty source' => [['source' => ' ', 'translations' => ['fr' => 'Bonjour']]],
      'source not a string' => [['source' => ['Hello'], 'translations' => []]],
      'translations not an object' => [['source' => 'Hello', 'translations' => 'Bonjour']],
      'translation not a string' => [['source' => 'Hello', 'translations' => ['fr' => ['Bonjour']]]],
      'no body' => [NULL],
    ];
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
