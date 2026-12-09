<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_dashboard\Form\CkeditorFieldForm;
use Drupal\vactory_dashboard\Form\ContentTypesSettingsForm;
use Drupal\vactory_dashboard\Form\DashboardWidgetVisibilityForm;
use Drupal\vactory_dashboard\Form\MyDashboardSettings;
use Drupal\vactory_dashboard\Form\MyDashboardSettingsSupport;
use Drupal\vactory_dashboard\Form\RedmineSettingsForm;
use Drupal\vactory_dashboard\Form\SSLDomaineSettingsForm;
use Drupal\vactory_dashboard\Form\VactoryDashboardSettingsForm;
use Drupal\vactory_dashboard\Service\SslService;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The module's forms are built as their routes build them.
 *
 * The form builder instantiates a form through the class resolver, so through
 * its create() method: the same path as the _form routes. Since Drupal 10.3,
 * ConfigFormBase expects the typed config manager in its constructor; in
 * Drupal 11 it is required.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class ConfigFormsBuildTest extends KernelTestBase {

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
    'vactory_dashboard_webform_test',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // vactory_dashboard is not enabled here (its services need many
    // modules): only the service a form needs is declared, as in
    // vactory_dashboard.services.yml.
    $container->register('vactory_dashboard.ssl_service', SslService::class)
      ->addArgument(new Reference('config.factory'))
      ->addArgument(new Reference('http_client'))
      ->addArgument(new Reference('logger.factory'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installConfig(['system', 'filter']);
  }

  /**
   * Every config form gets the config factory and the typed config manager.
   */
  public function testConfigFormsAreConstructed(): void {
    $typed_config_manager = new \ReflectionProperty(ConfigFormBase::class, 'typedConfigManager');
    $forms = [
      SSLDomaineSettingsForm::class,
      VactoryDashboardSettingsForm::class,
      MyDashboardSettings::class,
      MyDashboardSettingsSupport::class,
      ContentTypesSettingsForm::class,
      RedmineSettingsForm::class,
      DashboardWidgetVisibilityForm::class,
    ];
    foreach ($forms as $class) {
      $form = $this->container->get('class_resolver')->getInstanceFromDefinition($class);
      $this->assertTrue($typed_config_manager->isInitialized($form), "$class receives the typed config manager.");
      $this->assertSame($this->container->get('config.typed'), $typed_config_manager->getValue($form), $class);
    }
  }

  /**
   * Every form of the module is built.
   */
  public function testFormsAreBuilt(): void {
    $forms = [
      SSLDomaineSettingsForm::class => 'vactory_dashboard_ssl_domaine_settings_form',
      VactoryDashboardSettingsForm::class => 'vactory_dashboard_settings_form',
      MyDashboardSettings::class => 'advanced_dashboard_settings',
      MyDashboardSettingsSupport::class => 'advanced_dashboard_support',
      ContentTypesSettingsForm::class => 'advanced_dashboard_content_types',
      RedmineSettingsForm::class => 'vactory_dashboard_redmine_settings_form',
      DashboardWidgetVisibilityForm::class => 'dashboard_widget_visibility_form',
      CkeditorFieldForm::class => 'vactory_dashboard_ckeditor_field',
    ];
    foreach ($forms as $class => $form_id) {
      $form = $this->container->get('form_builder')->getForm($class);
      $this->assertSame($form_id, $form['#form_id'], $class);
    }
  }

  /**
   * The upload fields accept their extensions and refuse the others.
   *
   * The file validator receives the #upload_validators of the field, as on an
   * upload. Drupal 11 only knows constraint plugins (FileExtension,
   * FileSizeLimit): the file_validate_* names are removed.
   */
  public function testUploadValidators(): void {
    $fields = [
      [VactoryDashboardSettingsForm::class, ['image'], 'logo.webp'],
      [MyDashboardSettings::class, ['advanced_dashboard', 'tutorial_file'], 'manuel.pdf'],
      [MyDashboardSettingsSupport::class, ['image'], 'contact.png'],
    ];
    foreach ($fields as [$class, $parents, $accepted]) {
      $form = $this->container->get('form_builder')->getForm($class);
      $element = $form;
      foreach ($parents as $key) {
        $element = $element[$key];
      }
      $validators = $element['#upload_validators'];

      $violations = $this->validateUpload($accepted, $validators);
      $this->assertCount(0, $violations, "$class accepts $accepted.");

      $violations = $this->validateUpload('script.txt', $validators);
      $this->assertCount(1, $violations, "$class refuses script.txt.");
      $this->assertStringContainsString('Only files with the following extensions are allowed', (string) $violations[0]->getMessage());
    }
  }

  /**
   * Validates an uploaded file of 1 KB with the given upload validators.
   */
  protected function validateUpload(string $filename, array $validators) {
    $file = File::create([
      'uri' => 'public://' . $filename,
      'filename' => $filename,
      'filesize' => 1024,
    ]);
    return $this->container->get('file.validator')->validate($file, $validators);
  }

}
