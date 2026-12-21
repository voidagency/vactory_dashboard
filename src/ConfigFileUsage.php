<?php

namespace Drupal\vactory_dashboard;

use Drupal\file\FileInterface;

/**
 * Keeps the files referenced by the dashboard settings.
 *
 * A file uploaded by a settings form (logo, user manual, support image) is
 * kept by the config, not by an entity: it must be permanent and have a file
 * usage, or the cron deletes it once it is older than the temporary files
 * maximum age (Redmine #72460).
 *
 * The usage is recorded for module and type "vactory_dashboard", with the
 * config name as id.
 */
final class ConfigFileUsage {

  /**
   * Module and type of the file usage.
   */
  public const USAGE = 'vactory_dashboard';

  /**
   * The config keys that reference a file, by config name.
   */
  public const KEYS = [
    'vactory_dashboard.global.settings' => 'image',
    'vactory_dashboard.advanced.settings' => 'tutorial_file',
    'vactory_dashboard.advanced.support' => 'image',
  ];

  /**
   * Updates the file usages after a config value changed.
   *
   * The files no longer referenced lose their usage; the files referenced
   * become permanent and get a usage, once.
   *
   * @param string $config_name
   *   The config name, used as the usage id.
   * @param mixed $old_value
   *   The previous config value: file IDs, or an empty value.
   * @param mixed $new_value
   *   The new config value: file IDs, or an empty value.
   */
  public static function sync(string $config_name, $old_value, $new_value): void {
    $old = self::fileIds($old_value);
    $new = self::fileIds($new_value);
    $storage = \Drupal::entityTypeManager()->getStorage('file');
    $file_usage = \Drupal::service('file.usage');

    foreach ($storage->loadMultiple(array_diff($old, $new)) as $file) {
      $file_usage->delete($file, self::USAGE, self::USAGE, $config_name);
    }
    foreach ($storage->loadMultiple($new) as $file) {
      self::keep($file, $config_name);
    }
  }

  /**
   * Makes a file permanent, with one usage for the config.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param string $config_name
   *   The config name, used as the usage id.
   */
  public static function keep(FileInterface $file, string $config_name): void {
    if (!$file->isPermanent()) {
      $file->setPermanent();
      $file->save();
    }
    $file_usage = \Drupal::service('file.usage');
    $usages = $file_usage->listUsage($file);
    if (empty($usages[self::USAGE][self::USAGE][$config_name])) {
      $file_usage->add($file, self::USAGE, self::USAGE, $config_name);
    }
  }

  /**
   * Returns the file IDs of a config value.
   *
   * @param mixed $value
   *   A managed_file value (array of file IDs), a single ID, or empty.
   *
   * @return int[]
   *   The file IDs.
   */
  public static function fileIds($value): array {
    $ids = is_array($value) ? $value : [$value];
    $ids = array_filter($ids, static fn($id) => is_numeric($id) && (int) $id > 0);
    return array_values(array_unique(array_map('intval', $ids)));
  }

}
