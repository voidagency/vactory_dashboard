<?php

/**
 * @file
 * Prepares the dashboard e2e run (drush php:script).
 *
 * Creates a content type, a vocabulary, nodes, terms and a user who may only
 * create terms. Everything is named "e2e_dashboard*" and removed by
 * cleanup.php. Prints the ids as JSON.
 */

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

// The search index shipped by vactory_dashboard needs the node body storage.
if (!FieldStorageConfig::loadByName('node', 'body')) {
  FieldStorageConfig::create([
    'field_name' => 'body',
    'entity_type' => 'node',
    'type' => 'text_with_summary',
  ])->save();
}

$type = NodeType::load('e2e_dashboard') ?: NodeType::create(['type' => 'e2e_dashboard', 'name' => 'E2E dashboard']);
$type->save();
if (!FieldConfig::loadByName('node', 'e2e_dashboard', 'body')) {
  FieldConfig::create([
    'field_name' => 'body',
    'entity_type' => 'node',
    'bundle' => 'e2e_dashboard',
    'label' => 'Body',
  ])->save();
}

\Drupal::service('theme_installer')->install(['vactory_admin']);
\Drupal::service('module_installer')->install(['vactory_dashboard']);

if (!Vocabulary::load('e2e_dashboard')) {
  Vocabulary::create(['vid' => 'e2e_dashboard', 'name' => 'E2E dashboard'])->save();
}

$suffix = date('His');
$out = ['nodes' => [], 'terms' => []];
foreach (['to-delete', 'kept'] as $key) {
  $node = Node::create([
    'type' => 'e2e_dashboard',
    'title' => "E2E dashboard node $key $suffix",
    'status' => 1,
    'uid' => 1,
  ]);
  $node->save();
  $out['nodes'][$key] = ['id' => (int) $node->id(), 'title' => $node->label()];
}
foreach (['to-delete', 'protected'] as $key) {
  $term = Term::create(['vid' => 'e2e_dashboard', 'name' => "E2E dashboard term $key $suffix"]);
  $term->save();
  $out['terms'][$key] = ['id' => (int) $term->id(), 'name' => $term->label()];
}

$role = Role::load('e2e_dashboard_term_creator') ?: Role::create([
  'id' => 'e2e_dashboard_term_creator',
  'label' => 'E2E dashboard term creator',
]);
foreach ([
  'access dashboard',
  'access content',
  'access taxonomy overview',
  'create terms in e2e_dashboard',
] as $permission) {
  $role->grantPermission($permission);
}
$role->save();
if (!user_load_by_name('e2e_dashboard_term_creator')) {
  User::create([
    'name' => 'e2e_dashboard_term_creator',
    'mail' => 'e2e_dashboard_term_creator@example.com',
    'status' => 1,
    'roles' => ['e2e_dashboard_term_creator'],
  ])->save();
}

echo json_encode($out) . "\n";
