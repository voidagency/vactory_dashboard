<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\MediaInterface;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\KernelUploadFileSystem;
use Drupal\Tests\vactory_dashboard\Traits\DashboardHttpTrait;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The media uploads of the dashboard (Redmine #73372).
 *
 * Files, images and documents, through the HTTP kernel, as a user who may
 * create media.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class MediaUploadTest extends KernelTestBase {

  use DashboardHttpTrait;
  use MediaTypeCreationTrait;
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
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installEntitySchema('path_alias');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'file', 'image', 'media', 'vactory_dashboard']);
    user_role_grant_permissions(RoleInterface::AUTHENTICATED_ID, ['access content']);
    $this->createMediaType('image', ['id' => 'image']);
    $this->createMediaType('file', ['id' => 'file']);
    $this->createMediaType('file', ['id' => 'private_file']);
    // User 1 bypasses the access checks: take it before the test users.
    $this->createUser();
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
   * A user adds a public document, named as given.
   */
  public function testAddsPublicFile(): void {
    $this->logIn(['access dashboard', 'create file media']);

    $fields = ['fileName' => 'Annual report', 'isPublic' => '1'];
    $response = $this->post('/api/vactory-dashboard/media/add-file/file', $fields, 'file', 'report.pdf');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $media = $this->lastMedia();
    $this->assertSame('file', $media->bundle());
    $this->assertStringStartsWith('Annual report', $media->label());
    $file = $media->get('field_media_file')->entity;
    $this->assertStringStartsWith('public://', $file->getFileUri());
    $this->assertFileExists($file->getFileUri());
  }

  /**
   * A user adds a private document when the media type allows it.
   */
  public function testAddsPrivateFile(): void {
    $this->logIn(['access dashboard', 'create private_file media']);

    $fields = ['fileName' => 'Private report', 'isPublic' => '0'];
    $response = $this->post('/api/vactory-dashboard/media/add-file/private_file', $fields, 'file', 'report.pdf');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $file = $this->lastMedia()->get('field_media_file_1')->entity;
    $this->assertStringStartsWith('private://', $file->getFileUri());
    $this->assertFileExists($file->getFileUri());
  }

  /**
   * The stored file takes the sanitized name of the uploaded file.
   */
  public function testFileNameComesFromUploadedFile(): void {
    $account = $this->logIn(['access dashboard', 'create file media']);

    $fields = ['fileName' => 'report.php', 'isPublic' => '1'];
    $response = $this->post('/api/vactory-dashboard/media/add-file/file', $fields, 'file', 'report.php.pdf');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $file = $this->lastMedia()->get('field_media_file')->entity;
    $this->assertSame('report.php_.pdf', $file->getFilename());
    $this->assertSame((int) $account->id(), (int) $file->getOwnerId());
  }

  /**
   * A file of an extension the media type does not allow is refused.
   */
  public function testFileOfOtherExtensionIsRefused(): void {
    $this->logIn(['access dashboard', 'create file media']);

    $response = $this->post('/api/vactory-dashboard/media/add-file/file', ['fileName' => 'Script', 'isPublic' => '1'], 'file', 'script.php');

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->lastMedia());
  }

  /**
   * A user adds an image.
   */
  public function testAddsImage(): void {
    $account = $this->logIn(['access dashboard', 'create image media']);

    $response = $this->post('/api/vactory-dashboard/media/add-image/image', ['name' => 'Photo'], 'image', 'photo.php.png');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $media = $this->lastMedia();
    $this->assertSame('image', $media->bundle());
    $file = $media->get('field_media_image')->entity;
    $this->assertSame('photo.php_.png', $file->getFilename());
    $this->assertStringStartsWith('public://', $file->getFileUri());
    $this->assertSame((int) $account->id(), (int) $file->getOwnerId());
  }

  /**
   * A file that is not an image is refused as an image.
   */
  public function testImageThatIsNotAnImageIsRefused(): void {
    $this->logIn(['access dashboard', 'create image media']);

    $response = $this->post('/api/vactory-dashboard/media/add-image/image', ['name' => 'Photo'], 'image', 'photo.png', 'not an image');

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->lastMedia());
  }

  /**
   * A user adds documents and images in one upload.
   */
  public function testAddsDocuments(): void {
    $this->logIn(['access dashboard', 'create media', 'create file media', 'create image media']);

    $uploads = ['report.php.pdf', 'photo.png'];
    $response = $this->post('/api/vactory-dashboard/media/add-documents', [], 'documents', $uploads);

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(2, json_decode($response->getContent(), TRUE)['success_count']);
    $names = [];
    foreach ($this->container->get('entity_type.manager')->getStorage('media')->loadMultiple() as $media) {
      $names[] = $media->get($media->getSource()->getConfiguration()['source_field'])->entity->getFilename();
    }
    sort($names);
    $this->assertSame(['photo.png', 'report.php_.pdf'], $names);
  }

  /**
   * The documents upload gives the reason of each file refused.
   */
  public function testDocumentsGiveReasonOfRefusal(): void {
    $this->logIn(['access dashboard', 'create media', 'create file media', 'create image media']);
    $uploads = ['report.pdf', 'photo.png'];

    $response = $this->post('/api/vactory-dashboard/media/add-documents', [], 'documents', $uploads, 'not an image');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $content = json_decode($response->getContent(), TRUE);
    $this->assertSame(1, $content['success_count']);
    $this->assertSame(1, $content['failed_count']);
    $this->assertSame(['photo.png'], array_column($content['errors'] ?? [], 'name'));
    $this->assertNotEmpty($content['errors'][0]['error']);
  }

  /**
   * The documents upload needs the permission of each media type created.
   *
   * @param string[] $permissions
   *   The media permissions of the user.
   * @param string[] $created
   *   The files expected as media.
   */
  #[DataProvider('documentsPermissions')]
  public function testDocumentsNeedPermissionOfMediaType(array $permissions, array $created): void {
    $this->logIn(['access dashboard', 'create media', ...$permissions]);

    $response = $this->post('/api/vactory-dashboard/media/add-documents', [], 'documents', ['report.pdf', 'photo.png']);

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $names = [];
    foreach ($this->container->get('entity_type.manager')->getStorage('media')->loadMultiple() as $media) {
      $names[] = $media->get($media->getSource()->getConfiguration()['source_field'])->entity->getFilename();
    }
    $this->assertSame($created, $names);
  }

  /**
   * Media permissions and the files they let create.
   */
  public static function documentsPermissions(): array {
    return [
      'files only' => [['create file media'], ['report.pdf']],
      'images only' => [['create image media'], ['photo.png']],
    ];
  }

  /**
   * A list of files sent as the file of a media is refused.
   */
  public function testAddFileWithListOfFilesIsRefused(): void {
    $this->logIn(['access dashboard', 'create file media']);

    $fields = ['fileName' => 'Annual report', 'isPublic' => '1'];
    $response = $this->post('/api/vactory-dashboard/media/add-file/file', $fields, 'file', ['report.pdf']);

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->lastMedia());
  }

  /**
   * Out of range page and limit values of the media list are brought back.
   */
  public function testMediaListBoundsPageAndLimit(): void {
    $this->logIn(['access dashboard', 'access media overview', 'view media', 'create file media']);
    $this->post('/api/vactory-dashboard/media/add-file/file', ['fileName' => 'Annual report', 'isPublic' => '1'], 'file', 'report.pdf');

    foreach (['limit=0', 'page=-2', 'page=abc&limit=abc', 'page=99999999999999999999'] as $query) {
      $response = $this->send('GET', "/api/vactory-dashboard/media?$query");

      $this->assertSame(200, $response->getStatusCode(), $query . ' ' . $this->describe($response));
      $content = json_decode($response->getContent(), TRUE);
      $this->assertGreaterThanOrEqual(1, $content['page'], $query);
      $this->assertLessThanOrEqual(100000, $content['page'], $query);
      $this->assertGreaterThanOrEqual(1, $content['limit'], $query);
    }
  }

  /**
   * Posts a form with files.
   *
   * @param string $uri
   *   The path.
   * @param array $fields
   *   The text fields.
   * @param string $key
   *   The name of the file field.
   * @param string|string[] $names
   *   The client name of the file, or of each file (a list field).
   * @param string|null $content
   *   The content, by default a 1x1 PNG.
   */
  protected function post(string $uri, array $fields, string $key, string|array $names, ?string $content = NULL): Response {
    $files = [];
    foreach ((array) $names as $name) {
      $path = tempnam(sys_get_temp_dir(), 'vd');
      $this->tempFiles[] = $path;
      file_put_contents($path, $content ?? base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
      $files[] = new UploadedFile($path, $name, NULL, NULL, TRUE);
    }
    $token = $this->token();
    $request = Request::create($uri, 'POST', $fields, [], [$key => is_array($names) ? $files : $files[0]]);
    $request->headers->set('X-CSRF-Token', $token);
    $session = $this->session();
    $request->cookies->set($this->container->get('session_configuration')->getOptions($request)['name'], $session->getId());
    $request->setSession($session);
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The last media, NULL when none.
   */
  protected function lastMedia(): ?MediaInterface {
    return $this->last('media');
  }

  /**
   * The last entity of a type, NULL when none.
   */
  protected function last(string $entity_type) {
    $storage = $this->container->get('entity_type.manager')->getStorage($entity_type);
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort($storage->getEntityType()->getKey('id'), 'DESC')->range(0, 1)->execute();
    return $ids ? $storage->load(reset($ids)) : NULL;
  }

}
