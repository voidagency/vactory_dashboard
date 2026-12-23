<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_dashboard\Form\MyDashboardSettingsSupport;
use Drupal\vactory_dashboard\Form\VactoryDashboardSettingsForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The settings saved by the forms follow the config schema (Redmine #73019).
 *
 * Kernel tests check the config schema strictly: saving a key the schema does
 * not describe, or a value of another type, fails the test.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class SettingsConfigSchemaTest extends KernelTestBase {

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
    'filter',
    'text',
    'node',
    'taxonomy',
    'path_alias',
    'language',
    'locale',
    'token',
    'metatag',
    'vactory_dashboard',
    'vactory_dashboard_webform_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'filter']);
    // User 1 bypasses the access checks: take it before the test user.
    $this->createUser();
    $this->setCurrentUser($this->createUser());
  }

  /**
   * The general settings form saves every key with its schema type.
   */
  public function testGlobalSettings(): void {
    $logo = $this->createFile('logo.png');
    $this->submit(VactoryDashboardSettingsForm::class, [
      'menu_id' => 'main',
      'image' => ['fids' => (string) $logo->id()],
      'dashboard' => 1,
      // A programmatic submission unchecks a checkbox with NULL.
      'pagespeed_btn' => NULL,
      'clear_cache_btn' => 1,
      'display_format' => 'select',
    ]);

    $config = $this->config('vactory_dashboard.global.settings');
    $this->assertSame('main', $config->get('menu_id'));
    $this->assertSame([(int) $logo->id()], $config->get('image'));
    $this->assertTrue($config->get('dashboard'));
    $this->assertFalse($config->get('pagespeed_btn'));
    $this->assertTrue($config->get('clear_cache_btn'));
    $this->assertSame('select', $config->get('display_format'));
    $this->assertSame(['en' => 'en'], $config->get('dashboard_languages'));
  }

  /**
   * The support settings form saves every key with its schema type.
   */
  public function testSupportSettings(): void {
    $image = $this->createFile('contact.png');
    $this->submit(MyDashboardSettingsSupport::class, [
      'first_name' => 'First',
      'last_name' => 'Last',
      'title' => 'Support',
      'email' => 'support@example.com',
      'phone' => '0600000000',
      'image' => ['fids' => (string) $image->id()],
    ]);

    $config = $this->config('vactory_dashboard.advanced.support');
    $this->assertSame('support@example.com', $config->get('email'));
    $this->assertSame([(int) $image->id()], $config->get('image'));
  }

  /**
   * The values found in exported configs of projects follow the schema.
   *
   * Lists keyed by ID, an empty file list exported as {}, checkboxes saved as
   * 0 or 1, an empty support email: saving them (a config import) does not
   * fail.
   */
  public function testExportedValues(): void {
    $this->container->get('config.factory')->getEditable('vactory_dashboard.global.settings')
      ->setData([
        'menu_id' => 'main',
        'dashboard_webforms' => ['contact' => 'contact'],
        'dashboard_content_types' => ['page' => 'page'],
        'dashboard_taxonomies' => ['tags' => 'tags'],
        'dashboard_languages' => ['fr' => 'fr'],
        'image' => ['957'],
        'dashboard' => 0,
        'pagespeed_btn' => 1,
      ])
      ->save();
    $this->container->get('config.factory')->getEditable('vactory_dashboard.advanced.support')
      ->setData([
        'first_name' => '',
        'last_name' => '',
        'title' => 'Support',
        'email' => '',
        'phone' => '',
        'image' => [],
      ])
      ->save();

    $config = $this->config('vactory_dashboard.global.settings');
    $this->assertSame([957], $config->get('image'));
    $this->assertFalse($config->get('dashboard'));
    $this->assertTrue($config->get('pagespeed_btn'));
    $this->assertSame([], $this->config('vactory_dashboard.advanced.support')->get('image'));
  }

  /**
   * Submits a form through the form builder.
   */
  protected function submit(string $form_class, array $values): void {
    $form_state = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm($form_class, $form_state);
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * Creates a temporary file of the current user, as an upload does.
   */
  protected function createFile(string $filename): File {
    $uri = 'public://' . $filename;
    file_put_contents($uri, 'image');
    $file = File::create([
      'uri' => $uri,
      'filename' => $filename,
      'uid' => $this->container->get('current_user')->id(),
    ]);
    $file->setTemporary();
    $file->save();
    return $file;
  }

}
