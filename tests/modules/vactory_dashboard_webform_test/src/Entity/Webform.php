<?php

namespace Drupal\vactory_dashboard_webform_test\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\Attribute\ConfigEntityType;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Minimal webform entity type: the dashboard settings form lists webforms.
 *
 * Drupal 10 discovers entity types by annotation, Drupal 11 by attribute.
 *
 * @ConfigEntityType(
 *   id = "webform",
 *   label = @Translation("Webform"),
 *   config_prefix = "webform",
 *   entity_keys = {
 *     "id" = "id",
 *     "label" = "title",
 *   },
 *   config_export = {
 *     "id",
 *     "title",
 *   },
 * )
 */
#[ConfigEntityType(
  id: 'webform',
  label: new TranslatableMarkup('Webform'),
  config_prefix: 'webform',
  entity_keys: [
    'id' => 'id',
    'label' => 'title',
  ],
  config_export: [
    'id',
    'title',
  ],
)]
class Webform extends ConfigEntityBase {

  /**
   * The machine name.
   *
   * @var string
   */
  protected $id;

  /**
   * The title.
   *
   * @var string
   */
  protected $title;

}
