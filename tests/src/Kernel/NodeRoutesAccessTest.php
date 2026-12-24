<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\Traits\DashboardHttpTrait;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Access to the node pages and save routes of a content type (Redmine #73372).
 *
 * The routes carry the content type ({bundle}) and the node ({nid}): the node
 * must be of that type, and the user must be allowed to update it (edit,
 * translation, save of an edit) or to create a node of the type (add, save
 * of a new node).
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class NodeRoutesAccessTest extends KernelTestBase {

  use DashboardHttpTrait;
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
    'path',
    'path_alias',
    'pathauto',
    'taxonomy',
    'block',
    'block_content',
    'language',
    'locale',
    'content_translation',
    'token',
    'metatag',
    'twig_tweak',
    'vactory_dashboard',
  ];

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
    $this->installConfig(['system', 'user', 'filter', 'node', 'pathauto', 'vactory_dashboard']);
    user_role_grant_permissions(RoleInterface::AUTHENTICATED_ID, ['access content']);

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
    // Node 1: an article; node 2: a page; both of user 1.
    Node::create(['type' => 'article', 'title' => 'Article', 'uid' => 1])->save();
    Node::create(['type' => 'page', 'title' => 'Page', 'uid' => 1, 'status' => 0])->save();
  }

  /**
   * An editor of the content type saves an edit of a node of that type.
   */
  public function testEditorSavesNodeOfTheType(): void {
    $this->logIn(['access dashboard', 'edit any article content']);

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/edit/1/save', $this->edit(), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Changed', $this->title(1));
  }

  /**
   * With "edit own", the user saves an edit of an own node.
   */
  public function testEditOwnSavesOwnNode(): void {
    $account = $this->logIn(['access dashboard', 'edit own article content']);
    $node = Node::create(['type' => 'article', 'title' => 'Own', 'uid' => $account->id()]);
    $node->save();

    $response = $this->send('POST', "/api/vactory-dashboard/article/node/edit/{$node->id()}/save", $this->edit(), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Changed', $this->title((int) $node->id()));
  }

  /**
   * The save of an edit of a node of another type changes nothing.
   */
  public function testSaveEditOfNodeOfAnotherTypeIsDenied(): void {
    $this->logIn(['access dashboard', 'edit any article content']);

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/edit/2/save', $this->edit(), $this->token());

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Page', $this->title(2));
  }

  /**
   * The save of an edit needs the update access to the node.
   *
   * @param string[] $permissions
   *   The permissions of the user, on the article type.
   */
  #[DataProvider('withoutUpdateAccess')]
  public function testSaveEditWithoutUpdateAccessIsDenied(array $permissions): void {
    $this->logIn(['access dashboard', ...$permissions]);

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/edit/1/save', $this->edit(), $this->token());

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Article', $this->title(1));
  }

  /**
   * Permissions on the article type without the update access to node 1.
   */
  public static function withoutUpdateAccess(): array {
    return [
      'view revisions' => [['view article revisions']],
      'create' => [['create article content']],
      'delete any' => [['delete any article content']],
      // Node 1 belongs to user 1.
      'edit own' => [['edit own article content']],
    ];
  }

  /**
   * With "edit own", the user saves the translation the user owns.
   */
  public function testEditOwnSavesOwnTranslation(): void {
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $account = $this->logIn(['access dashboard', 'edit own article content']);
    $node = Node::load(1);
    $node->addTranslation('fr', ['title' => 'Article FR', 'uid' => $account->id()])->save();

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/edit/1/save', ['language' => 'fr'] + $this->edit(), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Article', $this->title(1));
  }

  /**
   * The language of the body is the one checked and saved, any content type.
   *
   * @param string $language
   *   The language of the body.
   * @param string|null $content_type
   *   The content type of the request.
   */
  #[DataProvider('editedLanguages')]
  public function testLanguageOfBodyIsChecked(string $language, ?string $content_type): void {
    $this->addFrench();
    $account = $this->logIn(['access dashboard', 'edit own article content']);
    Node::load(1)->addTranslation('fr', ['title' => 'Article FR', 'uid' => $account->id()])->save();
    $body = ['language' => $language] + $this->edit();

    $response = $this->sendWithContentType('/fr/api/vactory-dashboard/article/node/edit/1/save', $body, $content_type);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $node = $storage->load(1);
    if ($language === 'fr') {
      $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
      $this->assertSame('Changed', $node->getTranslation('fr')->label());
    }
    else {
      $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
      $this->assertSame('Article FR', $node->getTranslation('fr')->label());
    }
    $this->assertSame('Article', $node->label());
  }

  /**
   * Languages of the body and content types of the request.
   */
  public static function editedLanguages(): array {
    return [
      'own translation, JSON' => ['fr', 'application/json'],
      'own translation, no content type' => ['fr', NULL],
      'other translation, JSON' => ['en', 'application/json'],
      'other translation, no content type' => ['en', NULL],
      'other translation, text' => ['en', 'text/plain'],
    ];
  }

  /**
   * A body that is not JSON is refused.
   */
  public function testBodyNotJsonIsRefused(): void {
    $this->logIn(['access dashboard', 'edit any article content']);

    $response = $this->sendWithContentType('/api/vactory-dashboard/article/node/edit/1/save', NULL, 'text/plain', 'language=fr');

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Article', $this->title(1));
  }

  /**
   * The update access is the one of the latest revision, the one edited.
   *
   * @param bool $draft_of_user
   *   Whether the user owns the latest revision (else the default one).
   */
  #[DataProvider('ownerOfRevisions')]
  public function testUpdateAccessOfLatestRevision(bool $draft_of_user): void {
    $account = $this->logIn(['access dashboard', 'edit own article content']);
    $node = Node::create(['type' => 'article', 'title' => 'Published', 'uid' => $draft_of_user ? 1 : $account->id()]);
    $node->save();
    $node->setNewRevision();
    $node->isDefaultRevision(FALSE);
    $node->set('uid', $draft_of_user ? $account->id() : 1);
    $node->setTitle('Draft');
    $node->save();

    $response = $this->send('POST', "/api/vactory-dashboard/article/node/edit/{$node->id()}/save", $this->edit(), $this->token());

    $this->assertSame($draft_of_user ? 200 : 403, $response->getStatusCode(), $this->describe($response));
    $this->assertSame($draft_of_user ? 'Changed' : 'Draft', $this->title((int) $node->id()));
  }

  /**
   * Owners of the revisions: the latest one or the default one.
   */
  public static function ownerOfRevisions(): array {
    return [
      'latest revision of the user' => [TRUE],
      'default revision of the user' => [FALSE],
    ];
  }

  /**
   * An editor of the content type opens the edit and translation pages.
   */
  public function testEditorOpensEditPages(): void {
    $account = $this->logIn(['access dashboard', 'edit any article content']);

    $this->assertTrue(Url::fromUserInput('/admin/dashboard/article/edit/1')->access($account));
    $this->assertTrue(Url::fromUserInput('/admin/dashboard/article/edit/1/add/translation')->access($account));
  }

  /**
   * The edit and translation pages need the update access, on a node of type.
   *
   * @param string $path
   *   The path of the page.
   * @param string[] $permissions
   *   The permissions of the user.
   */
  #[DataProvider('editPagesDenied')]
  public function testEditPagesDenied(string $path, array $permissions): void {
    $account = $this->logIn(['access dashboard', ...$permissions]);

    $this->assertFalse(Url::fromUserInput($path)->access($account));
  }

  /**
   * Edit pages and permissions that do not give access to them.
   */
  public static function editPagesDenied(): array {
    return [
      'edit, node of another type' => ['/admin/dashboard/article/edit/2', ['edit any article content']],
      'edit, view revisions' => ['/admin/dashboard/article/edit/1', ['view article revisions']],
      'edit, edit own' => ['/admin/dashboard/article/edit/1', ['edit own article content']],
      'translation, node of another type' => [
        '/admin/dashboard/article/edit/2/add/translation',
        ['edit any article content'],
      ],
      'translation, view revisions' => ['/admin/dashboard/article/edit/1/add/translation', ['view article revisions']],
    ];
  }

  /**
   * A creator of the content type opens the add page and creates a node.
   */
  public function testCreatorCreatesNodeOfTheType(): void {
    $account = $this->logIn(['access dashboard', 'create article content']);
    $this->assertTrue(Url::fromUserInput('/admin/dashboard/article/add')->access($account));

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/save', $this->creation('article'), $this->token());

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(['article' => 2, 'page' => 1], $this->countByType());
  }

  /**
   * The add page and the save of a new node need the create access.
   */
  public function testCreationWithoutCreateAccessIsDenied(): void {
    $account = $this->logIn(['access dashboard', 'edit any article content']);
    $this->assertFalse(Url::fromUserInput('/admin/dashboard/article/add')->access($account));

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/save', $this->creation('article'), $this->token());

    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(['article' => 1, 'page' => 1], $this->countByType());
  }

  /**
   * The save of a new node creates a node of the type of the route only.
   */
  public function testCreationOfAnotherTypeIsRefused(): void {
    $this->logIn(['access dashboard', 'create article content']);

    $response = $this->send('POST', '/api/vactory-dashboard/article/node/save', $this->creation('page'), $this->token());

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(['article' => 1, 'page' => 1], $this->countByType());
  }

  /**
   * Adds French, with its URL prefix "fr".
   */
  protected function addFrench(): void {
    $this->installConfig(['language']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    // The language path processor is registered on a multilingual site.
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
  }

  /**
   * Sends a POST with a body and a given content type.
   */
  protected function sendWithContentType(string $uri, ?array $body, ?string $content_type, ?string $raw = NULL): Response {
    $token = $this->token();
    $request = Request::create($uri, 'POST', [], [], [], [], $raw ?? json_encode($body));
    $request->headers->remove('Content-Type');
    if ($content_type !== NULL) {
      $request->headers->set('Content-Type', $content_type);
    }
    $request->headers->set('X-CSRF-Token', $token);
    $session = $this->session();
    $request->cookies->set($this->container->get('session_configuration')->getOptions($request)['name'], $session->getId());
    $request->setSession($session);
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The body of the save of an edit, as sent by the edit page.
   */
  protected function edit(): array {
    return [
      'language' => 'en',
      'has_translation' => TRUE,
      'status' => TRUE,
      'fields' => ['title' => 'Changed'],
    ];
  }

  /**
   * The body of the save of a new node, as sent by the add page.
   */
  protected function creation(string $bundle): array {
    return [
      'bundle' => $bundle,
      'language' => 'en',
      'status' => TRUE,
      'fields' => ['title' => 'New'],
    ];
  }

  /**
   * The title of the latest revision of a node.
   */
  protected function title(int $nid): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->loadRevision($storage->getLatestRevisionId($nid))->label();
  }

  /**
   * The number of nodes by type.
   */
  protected function countByType(): array {
    $counts = [];
    foreach (['article', 'page'] as $type) {
      $counts[$type] = (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()
        ->accessCheck(FALSE)->condition('type', $type)->count()->execute();
    }
    return $counts;
  }

}
