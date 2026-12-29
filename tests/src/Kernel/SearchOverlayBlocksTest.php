<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\block\Entity\Block;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Search overlay blocks copied into the vactory_admin theme (Redmine #73590).
 *
 * At the installation of a theme, the block module copies the blocks of the
 * default theme into it: the search overlay of the front shows, without
 * style, at the top of the dashboard pages. These blocks are disabled, not
 * deleted; the other blocks of vactory_admin do not change.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class SearchOverlayBlocksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'block'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system']);
  }

  /**
   * Creates a block without checking that its plugin exists.
   */
  protected function createBlock(string $id, string $plugin, string $theme, bool $status = TRUE): void {
    Block::create([
      'id' => $id,
      'theme' => $theme,
      'region' => 'content',
      'plugin' => $plugin,
      'status' => $status,
      'settings' => ['id' => $plugin, 'label' => $id, 'provider' => 'system', 'label_display' => '0'],
    ])->trustData()->save();
  }

  /**
   * The status of a block, as stored.
   */
  protected function storedStatus(string $id): ?bool {
    $this->container->get('entity_type.manager')->getStorage('block')->resetCache([$id]);
    $block = Block::load($id);
    return $block ? $block->status() : NULL;
  }

  /**
   * The update disables the search overlay blocks of vactory_admin only.
   */
  public function testUpdateDisablesSearchOverlayBlocks(): void {
    $this->container->get('theme_installer')->install(['olivero', 'vactory_admin']);
    $this->container->get('module_installer')->install(['vactory_dashboard']);
    $this->createBlock('vactory_admin_vactorysearchoverlayv1', 'vactory_search_overlay_block1', 'vactory_admin');
    $this->createBlock('vactory_admin_vactorysearchoverlayv2', 'vactory_search_overlay_block2', 'vactory_admin');
    $this->createBlock('vactory_admin_tabs', 'local_tasks_block', 'vactory_admin');
    $this->createBlock('vactory_admin_other', 'system_powered_by_block', 'vactory_admin');
    $this->createBlock('olivero_vactorysearchoverlayv1', 'vactory_search_overlay_block1', 'olivero');

    $this->container->get('module_handler')->loadInclude('vactory_dashboard', 'install');
    $message = (string) vactory_dashboard_update_9974();

    $this->assertFalse($this->storedStatus('vactory_admin_vactorysearchoverlayv1'));
    $this->assertFalse($this->storedStatus('vactory_admin_vactorysearchoverlayv2'));
    $this->assertStringContainsString('vactory_admin_vactorysearchoverlayv1', $message);
    // The other blocks, and the block of the front theme, do not change.
    $this->assertTrue($this->storedStatus('vactory_admin_tabs'));
    $this->assertTrue($this->storedStatus('vactory_admin_other'));
    $this->assertTrue($this->storedStatus('olivero_vactorysearchoverlayv1'));

    // A second run changes nothing and says so.
    $this->assertStringContainsString('nothing to do', (string) vactory_dashboard_update_9974());
  }

  /**
   * The copy made at the installation of vactory_admin is disabled.
   */
  public function testInstallOfVactoryAdminDisablesTheCopy(): void {
    $this->container->get('module_installer')->install(['vactory_dashboard']);
    $this->container->get('theme_installer')->uninstall(['vactory_admin']);
    $this->container->get('theme_installer')->install(['olivero']);
    $this->config('system.theme')->set('default', 'olivero')->save();
    $this->createBlock('vactorysearchoverlayv1', 'vactory_search_overlay_block1', 'olivero');
    $this->createBlock('tabs', 'local_tasks_block', 'olivero');

    // The block module copies the blocks of the default theme.
    $this->container->get('theme_installer')->install(['vactory_admin']);

    $this->assertFalse($this->storedStatus('vactory_admin_vactorysearchoverlayv1'));
    $this->assertTrue($this->storedStatus('vactory_admin_tabs'));
    $this->assertTrue($this->storedStatus('vactorysearchoverlayv1'));
  }

}
