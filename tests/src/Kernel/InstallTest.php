<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The module installs on a site without its optional modules (#73024).
 *
 * The search index of the dashboard needs search_api, media, webform and the
 * body field: it was installed config, so the installation failed without
 * them. The dashboard pages need the vactory_admin theme.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class InstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The module and its dependencies install; the theme is installed.
   */
  public function testInstallOnBareSite(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);

    $this->container->get('module_installer')->install(['vactory_dashboard']);

    $module_handler = $this->container->get('module_handler');
    $this->assertTrue($module_handler->moduleExists('vactory_dashboard'));
    $this->assertTrue($module_handler->moduleExists('metatag'));
    $this->assertTrue($this->container->get('theme_handler')->themeExists('vactory_admin'));
    // Without search_api, the search index is not installed.
    $this->assertNull($this->config('search_api.index.vactory_dashboard_search')->get('id'));
  }

}
