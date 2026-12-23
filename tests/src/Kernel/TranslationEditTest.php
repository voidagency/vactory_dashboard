<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The interface translation edit route saves one row per language (#73061).
 *
 * The row is written by one query that inserts or updates: two simultaneous
 * saves of the same row (blur and Enter of the translation list) failed on
 * the primary key with the former select, then insert.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class TranslationEditTest extends KernelTestBase {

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
   * A translation is created, then updated, through the route.
   */
  public function testCreateThenUpdate(): void {
    $database = $this->container->get('database');
    $lid = $database->insert('locales_source')->fields(['source' => 'Hello', 'context' => ''])->execute();
    $this->logIn(['access dashboard', 'translate interface', 'administer content translation']);
    $token = $this->token();

    foreach (['Bonjour', 'Salut'] as $translation) {
      $response = $this->post('/api/vactory-dashboard/translations/edit', [
        'source' => 'Hello',
        'context' => '',
        'translations' => ['fr' => $translation],
      ], $token);
      $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    }

    $rows = $database->select('locales_target', 'lt')
      ->fields('lt', ['language', 'translation', 'customized'])
      ->condition('lid', $lid)
      ->execute()
      ->fetchAll(\PDO::FETCH_ASSOC);
    $this->assertSame([['language' => 'fr', 'translation' => 'Salut', 'customized' => '1']], array_map(static fn($row) => array_map('strval', $row), $rows));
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
