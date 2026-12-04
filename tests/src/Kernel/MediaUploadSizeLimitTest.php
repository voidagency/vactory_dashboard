<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_dashboard\Controller\DashboardMediaController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Upload of a file larger than the media field allows.
 *
 * The error message gives the file size and the maximum size, formatted with
 * ByteSizeMarkup (format_size() is removed from Drupal 11).
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class MediaUploadSizeLimitTest extends KernelTestBase {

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
    'image',
    'media',
    'text',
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
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['field', 'system', 'media']);

    $this->createMediaType('file', ['id' => 'document']);
    $field = FieldConfig::loadByName('media', 'document', 'field_media_file');
    $field->setSetting('max_filesize', '1 KB');
    $field->setSetting('file_extensions', 'txt pdf');
    $field->save();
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
   * A file over the limit is refused, with both sizes in the message.
   */
  public function testFileOverLimitIsRefused(): void {
    $this->setUpCurrentUser([], ['create document media']);

    $response = $this->upload(2048);

    $this->assertSame(400, $response->getStatusCode());
    $error = json_decode($response->getContent(), TRUE)['error'];
    $this->assertStringContainsString('rapport.txt', $error);
    $this->assertStringContainsString('2 KB', $error, 'File size formatted by ByteSizeMarkup.');
    $this->assertStringContainsString('(1 KB)', $error, 'Maximum size formatted by ByteSizeMarkup.');
  }

  /**
   * Without the media permission, the upload is denied before any check.
   */
  public function testUploadWithoutPermissionIsDenied(): void {
    $this->setUpCurrentUser();

    $response = $this->upload(2048);

    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Calls the controller with an uploaded file of the given size.
   */
  protected function upload(int $bytes) {
    $path = tempnam(sys_get_temp_dir(), 'vd_upload_');
    $this->tempFiles[] = $path;
    file_put_contents($path, str_repeat('a', $bytes));
    $file = new UploadedFile($path, 'rapport.txt', 'text/plain', NULL, TRUE);
    $request = new Request([], ['fileName' => 'rapport.txt'], [], [], ['file' => $file]);

    $controller = DashboardMediaController::create($this->container);
    return $controller->addFileUpload('document', $request);
  }

}
