<?php

declare(strict_types=1);

namespace Drupal\vactory_dashboard\Install\Requirements;

use Drupal\Core\Extension\InstallRequirementsInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;

/**
 * Install time requirements of the dashboard (Drupal 11.2+).
 *
 * The pages of the dashboard are rendered by the vactory_admin theme (theme
 * negotiator, @vactory_admin templates). A module cannot declare a theme in
 * its dependencies: its presence is checked here, and hook_install()
 * installs it.
 */
class VactoryDashboardRequirements implements InstallRequirementsInterface {

  /**
   * {@inheritdoc}
   */
  public static function getRequirements(): array {
    $requirements = [];
    if (!\Drupal::service('extension.list.theme')->exists('vactory_admin')) {
      $requirements['vactory_dashboard_theme'] = [
        'title' => t('Vactory Dashboard'),
        'description' => t('The vactory_admin theme is required by the dashboard and was not found.'),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirements;
  }

}
