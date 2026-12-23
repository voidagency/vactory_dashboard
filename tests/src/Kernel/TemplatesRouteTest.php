<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The templates route answers when a widgets folder is missing (#73020).
 *
 * /api/vactory-dashboard/templates lists the Dynamic Field widgets of every
 * platform. A platform whose folder did not exist made the route answer 500
 * (Symfony Finder throws on a missing folder): the templates of the page
 * editor of the dashboard stayed empty. The folder of the imported pages
 * (vactory_page_import) is missing until a first import, and was looked for
 * in sites/default/private even when the private files are elsewhere.
 *
 * The requests go through the HTTP kernel: routing, access check, then the
 * controller. Needs the fix of the profile (vactory_starter_kit PR #1228).
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class TemplatesRouteTest extends KernelTestBase {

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
    'token',
    'metatag',
    'vactory_dynamic_field',
    'vactory_page_import',
    'vactory_dashboard',
    'vactory_dashboard_templates_test',
  ];

  /**
   * The temporary folder that holds the private files directory.
   */
  protected string $temporaryRoot = '';

  /**
   * Private files directory, under folders that do not exist yet.
   */
  protected string $privateDirectory = '';

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    // Private files outside sites/default, as on sites whose private files
    // are a volume elsewhere; nothing imported yet.
    $this->temporaryRoot = sys_get_temp_dir() . '/vactory_dashboard_templates_' . bin2hex(random_bytes(6));
    $this->privateDirectory = $this->temporaryRoot . '/a/private';
    $this->setSetting('file_private_path', $this->privateDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access dashboard']));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (is_dir($this->temporaryRoot)) {
      $this->container->get('file_system')->deleteRecursive($this->temporaryRoot);
    }
    parent::tearDown();
  }

  /**
   * A platform without its folder: 200, the other templates are listed.
   */
  public function testMissingWidgetsFolder(): void {
    $data = $this->templates();

    $this->assertSame(['1 - Templates test sample'], array_column($data['Templates test'], 'name'));
    $this->assertSame('vactory_dashboard_templates_test:sample', $data['Templates test']['vactory_dashboard_templates_test:sample']['uuid']);
    // Neither the platform without folder nor the imported pages, before
    // any import, has a template.
    $uuids = array_merge(...array_map('array_keys', array_values($data)));
    $this->assertSame([], preg_grep('/^(vactory_dashboard_templates_missing_test|vactory_page_import):/', $uuids));
  }

  /**
   * After an import, its templates are listed, from the private files.
   */
  public function testImportedTemplatesAreListed(): void {
    $this->templates();

    // As the import writes them: private://imported-pages-df/<name>.
    $directory = $this->privateDirectory . '/imported-pages-df/imported_test';
    $this->container->get('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    file_put_contents($directory . '/settings.yml', "name: 'Imported test'\nmultiple: FALSE\ncategory: 'Imported content'\nenabled: TRUE\nfields: {}\n");

    $data = $this->templates();
    $this->assertSame(['1 - Imported test'], array_column($data['Imported content'] ?? [], 'name'));
  }

  /**
   * Each template has an image: the default one without capture (#73137).
   *
   * A template without capture had "screenshot": false, and the list of
   * templates showed an image without source.
   */
  public function testTemplatesWithoutCaptureHaveTheDefaultImage(): void {
    $data = $this->templates();

    $templates = array_merge(...array_values($data));
    $this->assertNotEmpty($templates);
    foreach ($templates as $uuid => $template) {
      $this->assertNotEmpty($template['screenshot'], "$uuid has an image.");
    }
    $this->assertStringEndsWith('/assets/images/default-screenshot.png', $templates['vactory_dashboard_templates_test:sample']['screenshot']);
  }

  /**
   * Requests the templates route, asserts a 200, returns its data.
   */
  protected function templates(): array {
    $request = Request::create('/api/vactory-dashboard/templates');
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $response = $this->container->get('http_kernel')->handle($request);

    $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), substr((string) $response->getContent(), 0, 500));
    $json = json_decode($response->getContent(), TRUE);
    $this->assertSame('Templates retrieved successfully', $json['message']);
    return $json['data'];
  }

}
