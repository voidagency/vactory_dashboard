<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;

/**
 * The services declared by the module point to existing classes.
 *
 * @group vactory_dashboard
 */
class ServiceDefinitionsTest extends KernelTestBase {

  /**
   * Every class of vactory_dashboard.services.yml exists.
   */
  public function testServiceClassesExist(): void {
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_dashboard.services.yml'))['services'];

    $missing = [];
    foreach ($services as $id => $definition) {
      $class = is_array($definition) ? ($definition['class'] ?? NULL) : NULL;
      if ($class !== NULL && !class_exists($class) && !interface_exists($class)) {
        $missing[] = "$id: $class";
      }
    }
    $this->assertGreaterThan(5, count($services));
    $this->assertSame([], $missing);
  }

}
