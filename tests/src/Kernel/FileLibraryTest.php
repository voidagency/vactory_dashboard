<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Component\Utility\Environment;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\KernelUploadFileSystem;
use Drupal\Tests\vactory_dashboard\Traits\DashboardHttpTrait;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * The file library of the image fields of the dashboard (Redmine #73372).
 *
 * The upload and the listing of files, through the HTTP kernel, as a user
 * with "access dashboard".
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class FileLibraryTest extends KernelTestBase {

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
   * A 1x1 PNG image.
   */
  protected const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x04\0\0\0\xb5\x1c\x0c\x02\0\0\0\x0bIDATx\xdacd`\0\0\0\x06\0\x020\x81\xd0/\0\0\0\0IEND\xaeB`\x82";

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
    $this->installEntitySchema('path_alias');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'file', 'vactory_dashboard']);
    user_role_grant_permissions(RoleInterface::AUTHENTICATED_ID, ['access content']);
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
   * A dashboard user uploads an image, stored under public://images.
   */
  public function testUploadsImage(): void {
    $this->logIn(['access dashboard']);

    $response = $this->upload('photo.png');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $file = $this->lastFile();
    $this->assertSame('photo.png', $file->getFilename());
    $this->assertSame('public://images/' . date('Y-m') . '/photo.png', $file->getFileUri());
    $this->assertTrue($file->isPermanent());
    $this->assertFileExists($file->getFileUri());
    $this->assertSame((int) $file->id(), (int) json_decode($response->getContent(), TRUE)['id']);
  }

  /**
   * The uploaded file belongs to the user who uploads it.
   */
  public function testUploadedFileBelongsToUser(): void {
    $account = $this->logIn(['access dashboard']);

    $response = $this->upload('photo.png');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame((int) $account->id(), (int) $this->lastFile()->getOwnerId());
  }

  /**
   * An SVG file is not accepted.
   */
  public function testSvgIsRefused(): void {
    $this->logIn(['access dashboard']);

    $response = $this->upload('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->lastFile());
  }

  /**
   * A file that is not an image is not accepted.
   */
  public function testFileThatIsNotAnImageIsRefused(): void {
    $this->logIn(['access dashboard']);

    $response = $this->upload('photo.png', 'not an image');

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->lastFile());
  }

  /**
   * The inner extensions of the name are renamed, as for the core uploads.
   */
  public function testInnerExtensionsAreRenamed(): void {
    $this->logIn(['access dashboard']);

    $response = $this->upload('photo.php.png');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('photo.php_.png', $this->lastFile()->getFilename());
  }

  /**
   * A file larger than the upload limit of the site is not accepted.
   */
  public function testFileLargerThanLimitIsRefused(): void {
    $limit = Environment::getUploadMaxSize();
    if ($limit <= 0 || $limit > 16 * 1024 * 1024) {
      $this->markTestSkipped('Upload limit of the environment above 16 MB.');
    }
    $this->logIn(['access dashboard']);

    // A valid image, made larger than the limit.
    $response = $this->upload('large.png', self::PNG . str_repeat('0', (int) $limit + 1));

    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->lastFile());
  }

  /**
   * The library lists the images, newest first, by page.
   */
  public function testListsImages(): void {
    $this->logIn(['access dashboard']);
    $first = $this->createFile('public://first.png');
    $second = $this->createFile('public://second.png');
    $this->createFile('public://document.pdf');

    $response = $this->send('GET', '/api/vactory-dashboard/files?type=image&page=1&limit=50');

    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $content = json_decode($response->getContent(), TRUE);
    $this->assertSame([$second->id(), $first->id()], array_column($content['data'], 'id'));
    $this->assertSame(2, $content['total']);
    $this->assertSame(1, $content['page']);
    $this->assertEquals(1, $content['pages']);
  }

  /**
   * The library does not list the files of the private file system.
   */
  public function testPrivateFilesAreNotListed(): void {
    $this->logIn(['access dashboard']);
    $public = $this->createFile('public://document.pdf');
    $this->createFile('private://webform/attachment.pdf');
    $this->createFile('private://photo.png');

    foreach (['all', 'document', 'image'] as $type) {
      $response = $this->send('GET', "/api/vactory-dashboard/files?type=$type");

      $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
      $content = json_decode($response->getContent(), TRUE);
      $expected = $type === 'image' ? [] : [$public->id()];
      $this->assertSame($expected, array_column($content['data'], 'id'), $type);
      $this->assertSame(count($expected), $content['total'], $type);
    }
  }

  /**
   * Out of range page and limit values are brought back into range.
   */
  public function testPageAndLimitAreBounded(): void {
    $this->logIn(['access dashboard']);
    $file = $this->createFile('public://photo.png');

    $queries = [
      'page=-2',
      'limit=0',
      'page=abc&limit=abc',
      'page=99999999999999999999',
      'page=9223372036854775807&limit=100',
    ];
    foreach ($queries as $query) {
      $response = $this->send('GET', "/api/vactory-dashboard/files?$query");

      $this->assertSame(200, $response->getStatusCode(), $query . ' ' . $this->describe($response));
      $content = json_decode($response->getContent(), TRUE);
      $this->assertGreaterThanOrEqual(1, $content['page'], $query);
      $this->assertLessThanOrEqual(100000, $content['page'], $query);
      if ($content['page'] === 1) {
        $this->assertSame([$file->id()], array_column($content['data'], 'id'), $query);
      }
      $this->assertGreaterThanOrEqual(1, $content['limit'], $query);
    }
  }

  /**
   * Uploads a file, as the file library does.
   *
   * @param string $name
   *   The name of the file on the client.
   * @param string|null $content
   *   The content, a 1x1 PNG by default.
   */
  protected function upload(string $name, ?string $content = NULL): Response {
    $path = tempnam(sys_get_temp_dir(), 'vd');
    $this->tempFiles[] = $path;
    file_put_contents($path, $content ?? self::PNG);
    $file = new UploadedFile($path, $name, NULL, NULL, TRUE);
    return $this->send('POST', '/api/vactory-dashboard/files/upload', NULL, $this->token(), $file);
  }

  /**
   * Creates a permanent file, with its content.
   */
  protected function createFile(string $uri): FileInterface {
    $directory = dirname($uri);
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($uri, 'content');
    $file = File::create(['uri' => $uri, 'uid' => 1, 'status' => 1]);
    $file->save();
    // The listing is ordered by creation time: one file per second.
    $file->set('created', \Drupal::time()->getRequestTime() + (int) $file->id())->save();
    return $file;
  }

  /**
   * The last managed file, NULL when none.
   */
  protected function lastFile(): ?FileInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('file');
    $storage->resetCache();
    $ids = $storage->getQuery()->accessCheck(FALSE)->sort('fid', 'DESC')->range(0, 1)->execute();
    return $ids ? $storage->load(reset($ids)) : NULL;
  }

}
