<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Page editor of the dashboard (Redmine #73137).
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class PageEditorTest extends KernelTestBase {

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
    'text',
    'node',
    'taxonomy',
    'path_alias',
    'language',
    'locale',
    'token',
    'metatag',
    'entity_reference_revisions',
    'paragraphs',
    'vactory_dashboard',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node']);
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access dashboard']));
  }

  /**
   * A block sent without the anchor title or other optional keys is saved.
   *
   * The multiple widget of the page editor sends no "anchor_title": the save
   * showed the PHP warning 'Undefined array key "anchor_title"'.
   */
  public function testBlockWithoutOptionalKeysIsSaved(): void {
    NodeType::create(['type' => 'vactory_page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'vactory_paragraph_block', 'label' => 'Block'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'cardinality' => -1,
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'vactory_page',
    ])->save();
    $node = Node::create(['type' => 'vactory_page', 'title' => 'Page']);
    $node->save();

    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
      $warnings[] = $message;
      return TRUE;
    }, E_WARNING | E_NOTICE);
    try {
      $this->container->get('vactory_dashboard.node_service')->saveParagraphsInNode($node, [
        ['bundle' => 'vactory_paragraph_block', 'blockType' => 'system_branding_block'],
      ], 'en');
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], $warnings);
    $this->assertCount(1, $node->get('field_vactory_paragraphs'));
  }

  /**
   * The rich text field of the editor has no empty Alpine expression.
   *
   * The pages ask for it with an empty "required" (and "xmodel") when they
   * have none: the field came with :required="", a JavaScript syntax error
   * on load ("Unexpected token '}'").
   */
  public function testWysiwygFieldWithoutEmptyExpression(): void {
    $this->logIn(['access dashboard']);
    $token = $this->token();

    foreach ([
      ['isMultiple' => TRUE, 'required' => '', 'xmodel' => ''],
      ['required' => '', 'xmodel' => ''],
    ] as $body) {
      $response = $this->post('/api/dashboard/wysiwyg', $body, $token);
      $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
      $html = json_decode((string) $response->getContent(), TRUE)['html'] ?? '';
      $this->assertStringContainsString(':required="', $html);
      $this->assertDoesNotMatchRegularExpression('/\s(:[\w.-]+|x-[\w.:-]+|@[\w.:-]+)=""/', $html, 'No empty Alpine expression.');
    }
  }

  /**
   * The banner image selectors have no empty Alpine expression.
   *
   * The media selector printed :required="{{ required }}": empty when the
   * including template gives no value, as the banner settings of the page
   * editor.
   */
  public function testBannerSelectorsWithoutEmptyExpression(): void {
    $html = (string) $this->container->get('twig')
      ->load('@vactory_dashboard/node/_components/banner-settings.html.twig')
      ->render(['banner' => ['node_banner_image' => TRUE, 'node_banner_mobile_image' => TRUE]]);

    $this->assertStringContainsString('media-selector', $html);
    $this->assertDoesNotMatchRegularExpression('/\s(:[\w.-]+|x-[\w.:-]+|@[\w.:-]+)=""/', $html, 'No empty Alpine expression.');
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
