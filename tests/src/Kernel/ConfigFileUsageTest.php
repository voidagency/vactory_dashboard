<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_dashboard\Form\MyDashboardSettings;
use Drupal\vactory_dashboard\Form\MyDashboardSettingsSupport;
use Drupal\vactory_dashboard\Form\VactoryDashboardSettingsForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The files sent by the settings forms are kept (Redmine #72460).
 *
 * The logo, the user manual and the support image are referenced by the
 * config only: they must be permanent and have a file usage, or the cron
 * deletes them.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class ConfigFileUsageTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * vactory_dashboard is not enabled here (its services need many modules):
   * its config schema is not loaded. The global settings and the support
   * settings have no complete schema anyway: the keys the forms save (logo,
   * menu, support contact) are not all described.
   */
  protected static $configSchemaCheckerExclusions = [
    'vactory_dashboard.global.settings',
    'vactory_dashboard.advanced.settings',
    'vactory_dashboard.advanced.support',
  ];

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
   * The settings forms with a file field.
   *
   * @return array
   *   Form class, file field, config name and key, other values to submit.
   */
  public static function providerForms(): array {
    return [
      'logo' => [
        VactoryDashboardSettingsForm::class,
        'image',
        'vactory_dashboard.global.settings',
        ['menu_id' => 'main'],
      ],
      'user manual' => [
        MyDashboardSettings::class,
        'tutorial_file',
        'vactory_dashboard.advanced.settings',
        [],
      ],
      'support image' => [
        MyDashboardSettingsSupport::class,
        'image',
        'vactory_dashboard.advanced.support',
        [
          'first_name' => 'First',
          'last_name' => 'Last',
          'title' => 'Support',
          'email' => 'support@example.com',
          'phone' => '0600000000',
        ],
      ],
    ];
  }

  /**
   * The file sent is permanent, with one usage, also after a new save.
   */
  #[DataProvider('providerForms')]
  public function testFileIsKept(string $form_class, string $field, string $config_name, array $values): void {
    $file = $this->createTemporaryFile();

    $this->submit($form_class, $field, $file, $values);

    $this->assertSame([(int) $file->id()], array_map('intval', $this->config($config_name)->get($field)));
    $file = $this->reload($file);
    $this->assertTrue($file->isPermanent(), 'The file is permanent.');
    $this->assertSame(1, $this->usageCount($file, $config_name));

    // Saving the form again does not add a usage.
    $this->submit($form_class, $field, $file, $values);
    $this->assertSame(1, $this->usageCount($this->reload($file), $config_name));
  }

  /**
   * A replaced file loses its usage; the new one gets it.
   */
  #[DataProvider('providerForms')]
  public function testReplacedFileLosesUsage(string $form_class, string $field, string $config_name, array $values): void {
    $old = $this->createTemporaryFile();
    $this->submit($form_class, $field, $old, $values);
    $new = $this->createTemporaryFile();

    $this->submit($form_class, $field, $new, $values);

    $this->assertSame(0, $this->usageCount($this->reload($old), $config_name));
    $new = $this->reload($new);
    $this->assertTrue($new->isPermanent(), 'The new file is permanent.');
    $this->assertSame(1, $this->usageCount($new, $config_name));
  }

  /**
   * The update keeps the files already referenced by the settings.
   */
  public function testUpdateKeepsExistingFiles(): void {
    $logo = $this->createTemporaryFile();
    $manual = $this->createTemporaryFile();
    $deleted = $this->createTemporaryFile();
    $deleted_id = (int) $deleted->id();
    $deleted->delete();
    $config_factory = $this->container->get('config.factory');
    $config_factory->getEditable('vactory_dashboard.global.settings')->set('image', [$logo->id()])->save();
    $config_factory->getEditable('vactory_dashboard.advanced.settings')->set('tutorial_file', [$manual->id()])->save();
    $config_factory->getEditable('vactory_dashboard.advanced.support')->set('image', [$deleted_id])->save();
    require_once dirname(__DIR__, 3) . '/vactory_dashboard.install';

    $message = (string) vactory_dashboard_update_9972();

    $this->assertSame('Dashboard settings files kept: 2; already deleted: 1.', $message);
    $expected = [
      [$logo, 'vactory_dashboard.global.settings'],
      [$manual, 'vactory_dashboard.advanced.settings'],
    ];
    foreach ($expected as [$file, $config_name]) {
      $file = $this->reload($file);
      $this->assertTrue($file->isPermanent(), "The file of $config_name is permanent.");
      $this->assertSame(1, $this->usageCount($file, $config_name));
    }

    // Run again: no usage added.
    vactory_dashboard_update_9972();
    $this->assertSame(1, $this->usageCount($this->reload($logo), 'vactory_dashboard.global.settings'));
  }

  /**
   * Submits a settings form with a file, as an upload would leave it.
   */
  protected function submit(string $form_class, string $field, FileInterface $file, array $values): void {
    $form_state = (new FormState())->setValues($values + [$field => ['fids' => (string) $file->id()]]);
    $this->container->get('form_builder')->submitForm($form_class, $form_state);
    $this->assertSame([], $form_state->getErrors(), "$form_class is submitted without error.");
  }

  /**
   * Creates a temporary file of the current user, as an upload does.
   */
  protected function createTemporaryFile(): FileInterface {
    $uri = 'public://' . $this->randomMachineName() . '.png';
    file_put_contents($uri, 'image');
    $file = File::create([
      'uri' => $uri,
      'uid' => $this->container->get('current_user')->id(),
    ]);
    $file->setTemporary();
    $file->save();
    return $file;
  }

  /**
   * Loads the file again from the database.
   */
  protected function reload(FileInterface $file): FileInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('file');
    $storage->resetCache([$file->id()]);
    return $storage->load($file->id());
  }

  /**
   * Returns the usage count of the file for the config.
   */
  protected function usageCount(FileInterface $file, string $config_name): int {
    $usages = $this->container->get('file.usage')->listUsage($file);
    return (int) ($usages['vactory_dashboard']['vactory_dashboard'][$config_name] ?? 0);
  }

}
