<?php

namespace Drupal\vactory_dashboard_templates_test\Plugin\vactory_dynamic_field\Platform;

use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A platform whose widgets folder does not exist (Redmine #73020).
 *
 * @PlatformProvider(
 *   id = "vactory_dashboard_templates_missing_test",
 *   title = @Translation("Dashboard templates missing folder test")
 * )
 */
class MissingFolderTestPlatform extends VactoryDynamicFieldPluginBase {

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $path = $container->get('extension.path.resolver')->getPath('module', 'vactory_dashboard_templates_test');
    $instance->setWidgetsPath($path . '/no-widgets');
    return $instance;
  }

}
