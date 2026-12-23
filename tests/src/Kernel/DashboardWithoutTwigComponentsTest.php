<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The dashboard renders without the "twigComponents" namespace (#73214).
 *
 * The layout and the sidebar of the dashboard include icons of the
 * "@twigComponents" Twig namespace, declared by a theme of the project, not
 * by the module. Without it (test stack, site without that theme), the page
 * answered 500: "@twigComponents/icons/users.html.twig" not found. The module
 * ships its own icons as fallback.
 *
 * The request goes through the HTTP kernel, under the default theme of a
 * Kernel test (no "twigComponents" namespace).
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class DashboardWithoutTwigComponentsTest extends KernelTestBase {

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
    'path_alias',
    'language',
    'locale',
    'token',
    'metatag',
    // drupal_url() of the layout.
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
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'vactory_dashboard']);
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
    // "access user profiles" shows the people link of the sidebar, with its
    // icon.
    $this->setCurrentUser($this->createUser([
      'access dashboard',
      'access user profiles',
    ]));
  }

  /**
   * The home of the dashboard renders its layout, sidebar and icons.
   */
  public function testHomeRendersWithoutTwigComponents(): void {
    $this->assertFalse(in_array('twigComponents', $this->container->get('twig.loader.filesystem')->getNamespaces(), TRUE));

    $response = $this->get('/admin/dashboard');

    $this->assertSame(200, $response->getStatusCode(), substr((string) $response->getContent(), 0, 2000));
    $content = (string) $response->getContent();
    // The people link of the sidebar, with its icon.
    $this->assertStringContainsString('M12 4.354a4 4 0 110 5.292', $content);
    // Search and close icons of the header.
    $this->assertStringContainsString('m21 21-5.197-5.197', $content);
    $this->assertStringContainsString('M6 18L18 6M6 6l12 12', $content);
  }

  /**
   * Sends a GET request through the HTTP kernel.
   */
  protected function get(string $path): Response {
    $request = Request::create($path);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    return $this->container->get('http_kernel')->handle($request);
  }

}
