<?php

/**
 * @file
 * Removes what setup.php created (drush php:script).
 *
 * The node body storage, the vactory_admin theme and the vactory_dashboard
 * module stay: other content may use them.
 */

use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;

$etm = \Drupal::entityTypeManager();
$nodes = $etm->getStorage('node')->loadByProperties(['type' => 'e2e_dashboard']);
$etm->getStorage('node')->delete($nodes);
if ($type = NodeType::load('e2e_dashboard')) {
  $type->delete();
}
$terms = $etm->getStorage('taxonomy_term')->loadByProperties(['vid' => 'e2e_dashboard']);
$etm->getStorage('taxonomy_term')->delete($terms);
if ($vocabulary = Vocabulary::load('e2e_dashboard')) {
  $vocabulary->delete();
}
if ($user = user_load_by_name('e2e_dashboard_term_creator')) {
  $user->delete();
}
if ($role = Role::load('e2e_dashboard_term_creator')) {
  $role->delete();
}
echo "ok\n";
