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
 * The interface translation edit and delete routes validate their input.
 *
 * Until 1.5.3 (#73171), a delete request without "source" answered 200 and
 * deleted nothing, and an edit request without one of its parameters
 * answered 404 ("Source string not found") or failed. Both get a 400 now,
 * and nothing is written. A valid request behaves as before; an edit without
 * "context" edits the source string without context.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class TranslationEditDeleteValidationTest extends KernelTestBase {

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
   * The lid of the source string "Hello".
   */
  protected int $lid;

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
    $database = $this->container->get('database');
    $this->lid = (int) $database->insert('locales_source')->fields(['source' => 'Hello', 'context' => ''])->execute();
    $database->insert('locales_target')->fields([
      'lid' => $this->lid,
      'language' => 'fr',
      'translation' => 'Bonjour',
      'customized' => 1,
    ])->execute();
    $this->logIn(['access dashboard', 'translate interface', 'administer content translation']);
  }

  /**
   * Returns the rows of locales_source and locales_target.
   */
  protected function rows(): array {
    $database = $this->container->get('database');
    return [
      $database->select('locales_source', 'ls')->fields('ls', ['lid', 'source', 'context'])->execute()->fetchAll(\PDO::FETCH_ASSOC),
      $database->select('locales_target', 'lt')->fields('lt', ['lid', 'language', 'translation'])->execute()->fetchAll(\PDO::FETCH_ASSOC),
    ];
  }

  /**
   * An invalid edit request gets a 400, and nothing is written.
   */
  #[DataProvider('invalidEditBodies')]
  public function testInvalidEdit(?array $body): void {
    $before = $this->rows();
    $response = $this->send('POST', '/api/vactory-dashboard/translations/edit', $body, $this->token());
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertStringContainsString('Invalid input', (string) $response->getContent());
    $this->assertSame($before, $this->rows());
  }

  /**
   * Edit bodies the route refuses.
   */
  public static function invalidEditBodies(): array {
    return [
      'no source' => [['context' => '', 'translations' => ['fr' => 'Salut']]],
      'empty source' => [['source' => ' ', 'context' => '', 'translations' => ['fr' => 'Salut']]],
      'source not a string' => [['source' => ['Hello'], 'context' => '', 'translations' => ['fr' => 'Salut']]],
      'context not a string' => [['source' => 'Hello', 'context' => ['x'], 'translations' => ['fr' => 'Salut']]],
      'no translations' => [['source' => 'Hello', 'context' => '']],
      'translations not an object' => [['source' => 'Hello', 'context' => '', 'translations' => 'Salut']],
      'translation not a string' => [['source' => 'Hello', 'context' => '', 'translations' => ['fr' => ['Salut']]]],
      'no body' => [NULL],
    ];
  }

  /**
   * A valid edit, with or without context, saves the translation.
   */
  public function testEdit(): void {
    $response = $this->send('POST', '/api/vactory-dashboard/translations/edit', [
      'source' => 'Hello',
      'translations' => ['fr' => 'Salut'],
    ], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame([['lid' => (string) $this->lid, 'language' => 'fr', 'translation' => 'Salut']], $this->rows()[1]);

    // An unknown source string: 404, as before.
    $response = $this->send('POST', '/api/vactory-dashboard/translations/edit', [
      'source' => 'Unknown',
      'context' => '',
      'translations' => ['fr' => 'Inconnu'],
    ], $this->token());
    $this->assertSame(404, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * An invalid delete request gets a 400, and nothing is deleted.
   */
  #[DataProvider('invalidDeleteBodies')]
  public function testInvalidDelete(?array $body): void {
    $before = $this->rows();
    $response = $this->send('POST', '/api/vactory-dashboard/translations/delete', $body, $this->token());
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertStringContainsString('Invalid input', (string) $response->getContent());
    $this->assertSame($before, $this->rows());
  }

  /**
   * Delete bodies the route refuses.
   */
  public static function invalidDeleteBodies(): array {
    return [
      'no source' => [['context' => '']],
      'empty source' => [['source' => '', 'context' => '']],
      'source not a string' => [['source' => 1, 'context' => '']],
      'context not a string' => [['source' => 'Hello', 'context' => ['x']]],
      'no body' => [NULL],
    ];
  }

  /**
   * A valid delete removes the source string and its translations.
   */
  public function testDelete(): void {
    // An unknown source string: 200 and nothing deleted, as before.
    $before = $this->rows();
    $body = ['source' => 'Unknown', 'context' => ''];
    $response = $this->send('POST', '/api/vactory-dashboard/translations/delete', $body, $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame($before, $this->rows());

    $response = $this->send('POST', '/api/vactory-dashboard/translations/delete', ['source' => 'Hello', 'context' => ''], $this->token());
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame([[], []], $this->rows());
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
