<?php

namespace Drupal\vactory_dashboard\Service;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\paragraphs\ParagraphsTypeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\vactory_dashboard\Constants\DashboardConstants;
use Drupal\Core\TypedData\TranslatableInterface;
use Drupal\views\Views;
use Drupal\field\Entity\FieldConfig;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\node\Entity\Node;

/**
 * Service for node utilities.
 */
class NodeService {

  private const SCHEDULER_PUBLISH_STATE = 'publish_state';
  private const SCHEDULER_UNPUBLISH_STATE = 'unpublish_state';
  private const SCHEDULER_MODERATION_FIELDS = [
    self::SCHEDULER_PUBLISH_STATE,
    self::SCHEDULER_UNPUBLISH_STATE,
  ];

  /**
   * The entity type manager.
   */
  protected $entityTypeManager;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The entity repository.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * The file URL generator service.
   *
   * Used to generate absolute or relative URLs for files.
   *
   * @var \Drupal\Core\File\FileUrlGeneratorInterface
   */
  protected $fileUrlGenerator;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  public function __construct(EntityTypeManagerInterface $entityTypeManager, EntityFieldManagerInterface $entityFieldManager, ConfigFactoryInterface $configFactory, EntityRepositoryInterface $entityRepository, FileUrlGeneratorInterface $fileUrlGenerator, ModuleHandlerInterface $moduleHandler) {
    $this->entityTypeManager = $entityTypeManager;
    $this->entityFieldManager = $entityFieldManager;
    $this->configFactory = $configFactory;
    $this->entityRepository = $entityRepository;
    $this->fileUrlGenerator = $fileUrlGenerator;
    $this->moduleHandler = $moduleHandler;
  }

  /**
   * Find the paragraph field name for a given bundle.
   *
   * Searches for any field that:
   * - Type: entity_reference_revisions
   * - Target type: paragraph
   *
   * @param string $bundle
   *   The bundle name.
   * @param string $entity_type
   *   The entity type (default: 'node').
   *
   * @return string|null
   *   The field name or NULL if not found.
   */
  public function getParagraphFieldName($bundle, $entity_type = 'node') {
    $fields = $this->entityFieldManager->getFieldDefinitions($entity_type, $bundle);

    foreach ($fields as $field_name => $field_definition) {
      // Check if it's entity_reference_revisions targeting paragraph
      if ($field_definition->getType() === 'entity_reference_revisions') {
        $settings = $field_definition->getSettings();
        if (isset($settings['target_type']) && $settings['target_type'] === 'paragraph') {
          return $field_name;
        }
      }
    }

    return NULL;
  }

  /**
   * Process node data.
   */
  public function processNode($entity, $fields) {
    $node_data = [];
    $current_language = \Drupal::languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_URL)
      ->getId();
    // Get node fields
    foreach ($fields as $field) {
      if ($field['type'] === 'autocomplete') {
        $field_name = $field['name'];
        $entity_reference_field = $entity->get($field_name);

        if ($field['multiple']) {
          $node_data[$field_name] = [];
          foreach ($entity_reference_field as $item) {
            if ($item->target_id) {
              $referenced_entity = $this->entityTypeManager->getStorage($field['target_type'])
                ->load($item->target_id);
              if ($referenced_entity) {
                $referenced_entity = $this->entityRepository->getTranslationFromContext($referenced_entity, $current_language);
                $node_data[$field_name][] = [
                  'id' => (string) $referenced_entity->id(),
                  'label' => $referenced_entity->label(),
                ];
              }
            }
          }
        }
        else {
          $target_id = $entity_reference_field->target_id;
          if ($target_id) {
            $referenced_entity = $this->entityTypeManager->getStorage($field['target_type'])
              ->load($target_id);
            if ($referenced_entity) {
              $referenced_entity = $this->entityRepository->getTranslationFromContext($referenced_entity, $current_language);

              $node_data[$field_name] = [
                'id' => (string) $referenced_entity->id(),
                'label' => $referenced_entity->label(),
              ];
            }
          }
          else {
            $node_data[$field_name] = NULL;
          }
        }
        continue;
      }

      if ($field['type'] === 'radios') {
        $target_id = $entity->get($field['name'])->target_id ?? NULL;
        if ($target_id !== NULL) {
          $node_data[$field['name']] = (string) $target_id;
        }
        else {
          $node_data[$field['name']] = $entity->get($field['name'])->value ?? "";
        }
        continue;
      }

      if ($field['type'] === 'colorapi_color_field') {
        $color_value = $entity->get($field['name'])->getValue();
        if (!empty($color_value) && isset($color_value[0]['color'])) {
          $node_data[$field['name']] = $color_value[0]['color'];
        } else {
          $node_data[$field['name']] = '';
        }
        continue;
      }

      if ($field['type'] === 'boolean') {
        $node_data[$field['name']] = (bool) $entity->get($field['name'])->value;
        continue;
      }

      if ($field['type'] === 'text_with_summary') {
        $node_data[$field['name']] = $entity->get($field['name'])->value ?? '';
        continue;
      }

      if ($field['type'] === 'block_field') {
        $values = $entity->get($field['name'])->getValue();
        $node_data[$field['name']] = [];
        foreach ($values as $item) {
          if (empty($item['plugin_id'])) {
            continue;
          }
          $node_data[$field['name']][] = $this->normalizeBlockFieldItem(
            $item['plugin_id'],
            $item['settings'] ?? [],
            TRUE
          );
        }
        continue;
      }

      // Handle Link field type with attributes.
      if ($field['type'] === 'link') {
        $link_value = $entity->get($field['name'])->getValue();
        if (!empty($link_value)) {
          $link_item = reset($link_value);
          $attributes = $link_item['options']['attributes'] ?? [];
          $node_data[$field['name']] = [
            'uri' => $link_item['uri'] ?? '',
            'title' => $link_item['title'] ?? '',
            'attributes' => [
              'target' => $attributes['target'] ?? '',
              'rel' => $attributes['rel'] ?? '',
              'class' => is_array($attributes['class'] ?? '') ? implode(' ', $attributes['class']) : ($attributes['class'] ?? ''),
              'id' => $attributes['id'] ?? '',
              'name' => $attributes['name'] ?? '',
              'accesskey' => $attributes['accesskey'] ?? '',
              'aria-label' => $attributes['aria-label'] ?? '',
            ],
          ];
        } else {
          $node_data[$field['name']] = [
            'uri' => '',
            'title' => '',
            'attributes' => [
              'target' => '',
              'rel' => '',
              'class' => '',
              'id' => '',
              'name' => '',
              'accesskey' => '',
              'aria-label' => '',
            ],
          ];
        }
        continue;
      }

      if ($field['type'] === 'field_wysiwyg_dynamic') {
        $this->prepareWysiwygDynamic($entity, $node_data, $field['name']);
        continue;
      }

      if ($field['type'] === 'daterange') {
        $values = $entity->get($field['name'])->getValue();
        $is_datetime = ($field['datetime_type'] ?? 'date') === 'datetime';
        $to_local = function ($value) use ($is_datetime) {
          if (empty($value)) {
            return '';
          }
          if (!$is_datetime) {
            return $value;
          }
          $date = \DateTime::createFromFormat(DateTimeItemInterface::DATETIME_STORAGE_FORMAT, $value, new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE));
          if (!$date) {
            return $value;
          }
          $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
          return $date->format('Y-m-d\TH:i:s');
        };
        if (!empty($values)) {
          // Cardinalité simple.
          $node_data[$field['name']] = [
            'value' => $to_local($values[0]['value'] ?? ''),
            'end_value' => $to_local($values[0]['end_value'] ?? ''),
          ];
        }
        else {
          $node_data[$field['name']] = [
            'value' => '',
            'end_value' => '',
          ];
        }
        continue;
      }

      if ($field['type'] === 'faqfield' || $field['name'] === 'field_faq') {
        // Récupérer les valeurs FAQ
        $faq_values = $entity->get($field['name'])->getValue();

        $formatted_faq = [];
        foreach ($faq_values as $item) {
          if (!empty($item['question']) || !empty($item['answer'])) {
            $formatted_faq[] = [
              'question' => $item['question'] ?? '',
              'answer' => $item['answer'] ?? '',
            ];
          }
        }

        $node_data[$field['name']] = $formatted_faq;
        continue;
      }

      if ($field['type'] === 'vactory_quiz_question' || $field['name'] === 'field_quiz_questions') {
        // Récupérer les valeurs Quiz Questions
        $quiz_values = $entity->get($field['name'])->getValue();

        $formatted_quiz = [];
        foreach ($quiz_values as $item) {
          if (!empty($item['question_text_value'])) {
            $quiz_item = [
              'question_number' => $item['question_number'] ?? '',
              'question_text_value' => $item['question_text_value'] ?? '',
              'question_text_format' => $item['question_text_format'] ?? 'basic_html',
              'question_type' => $item['question_type'] ?? 'multiple',
              'question_answers' => $item['question_answers'] ?? '[]',
              'question_reward' => $item['question_reward'] ?? 1,
              'question_penalty' => $item['question_penalty'] ?? 0,
            ];

            $formatted_quiz[] = $quiz_item;
          }
        }

        $node_data[$field['name']] = $formatted_quiz;
        continue;
      }

      // Handle Google Map field type
      if ($field['type'] === 'vactory_google_map_field') {
        $map_value = $entity->get($field['name'])->getValue();
        if (!empty($map_value)) {
          $map_item = reset($map_value);
          $node_data[$field['name']] = [
            'lat' => $map_item['lat'] ?? '',
            'lng' => $map_item['lon'] ?? '', // Database uses 'lon', we use 'lng' in frontend
            'zoom' => $map_item['zoom'] ?? 10,
            'type' => $map_item['type'] ?? 'roadmap',
            'address' => '',
          ];
        }
        else {
          $node_data[$field['name']] = [
            'lat' => '',
            'lng' => '',
            'zoom' => 10,
            'type' => 'roadmap',
            'address' => '',
          ];
        }
        continue;
      }

      // Handle social media links field type
      if ($field['type'] === 'social_media_links_field') {
        $values = $entity->get($field['name'])->getValue();
        $platform_values = [];
        $field_platforms = $field['platforms'] ?? [];
        foreach ($field_platforms as $platform_id => $platform_info) {
          $platform_values[$platform_id] = '';
        }

        foreach ($values as $item) {
          if (!empty($item['platform_values']) && is_array($item['platform_values'])) {
            foreach ($item['platform_values'] as $platform_id => $platform_value) {
              if (isset($platform_values[$platform_id])) {
                $platform_values[$platform_id] = $platform_value['value'] ?? '';
              }
            }
            continue;
          }

          if (isset($item['platform']) && isset($item['value'])) {
            $platform = $item['platform'];
            if (isset($platform_values[$platform])) {
              $platform_values[$platform] = $item['value'];
            }
          }
        }
        
        $node_data[$field['name']] = $platform_values;
        continue;
      }

      $media_target_type = $field['target_type'] ?? "";

      if (in_array($field['type'], [
          'remote_video',
          'file',
          'private_file',
          'image',
        ]) && $media_target_type === 'media') {
        $node_data[$field['name']] = $this->prepareMediaData($entity, $field['name'], $field['name'], $field['type']);
        continue;
      }

      if ($field['type'] === 'image') {
        // Handle image field type (stores files directly with alt/title)
        $image_value = $entity->get($field['name'])->getValue();
        if (!empty($image_value)) {
          $image_item = reset($image_value);
          if (!empty($image_item['target_id'])) {
            $file = $this->entityTypeManager->getStorage('file')->load($image_item['target_id']);
            if ($file instanceof FileInterface) {
              $node_data[$field['name']] = [
                'id' => $image_item['target_id'],
                'url' => $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri()),
                'alt' => $image_item['alt'] ?? '',
                'title' => $image_item['title'] ?? '',
                'width' => $image_item['width'] ?? NULL,
                'height' => $image_item['height'] ?? NULL,
              ];
            }
          }
        }
      }
      elseif ($field['type'] === "field_cross_content") {
        $node_data[$field['name']] = array_values(explode(" ", $entity->get($field['name'])->value ?? "") ?? []);
        $node_data[$field['name']] = array_filter($node_data[$field['name']], function($vccNode) {
          return $vccNode !== "";
        });
      }
      elseif (($field['type'] === 'checkboxes' || $field['type'] === 'select') && isset($field['target_type'])) {
        if ($field['multiple']) {
          $ids = $entity->get($field['name'])->getValue() ?? [];
          $node_data[$field['name']] = array_values(array_map(function($value) {
            return $value['target_id'];
          }, $ids));
        }
        else {
          $node_data[$field['name']] = $entity->get($field['name'])->target_id ?? NULL;
        }
      }
      elseif ($field['type'] === 'string' && !empty($field['multiple'])) {
        // Handle string fields with multiple values
        $values = $entity->get($field['name'])->getValue() ?? [];
        $node_data[$field['name']] = array_values(array_map(function($item) {
          return $item['value'] ?? '';
        }, $values));
        if (empty($node_data[$field['name']])) {
          $node_data[$field['name']] = [''];
        }
      }
      elseif ($field['type'] === 'select' && !empty($field['multiple'])) {
        // Handle plain (non entity reference) list fields with multiple values.
        $values = $entity->get($field['name'])->getValue() ?? [];
        $node_data[$field['name']] = array_values(array_map(function($item) {
          return $item['value'] ?? '';
        }, $values));
      }
      else {
        if ($field['type'] === 'datetime' && $field['settings']['datetime_type'] === 'datetime') {
          $datetime_value = $entity->get($field['name'])->value;
          if ($datetime_value) {
            $date = new \DateTime($datetime_value, new \DateTimeZone('UTC'));
            $date->setTimezone(new \DateTimeZone(date_default_timezone_get() ?? 'UTC'));
            $node_data[$field['name']] = $date->format('Y-m-d\TH:i:s');
          }
          else {
            $node_data[$field['name']] = "";
          }
        }
        else {
          $node_data[$field['name']] = $entity->get($field['name'])->value ?? "";
        }
      }
    }

    $paragraph_field = $this->getParagraphFieldName($entity->bundle());

    if ($paragraph_field && $entity->hasField($paragraph_field)) {
      $this->prepareVactoryParagraphsData($entity, $node_data, $paragraph_field);
    }

    if ($entity instanceof FieldableEntityInterface) {
      $this->prepareBannerData($entity, $node_data);
    }

    // Include scheduler fields if they exist.
    if ($entity->hasField('publish_on')) {
      $publish_on = $entity->get('publish_on')->value;
      $node_data['publish_on'] = $publish_on ? date('Y-m-d\TH:i', $publish_on) : '';
    }

    if ($entity->hasField('unpublish_on')) {
      $unpublish_on = $entity->get('unpublish_on')->value;
      $node_data['unpublish_on'] = $unpublish_on ? date('Y-m-d\TH:i', $unpublish_on) : '';
    }
    if ($entity instanceof NodeInterface) {
      $this->prepareSchedulerModerationData($entity, $node_data);

      // Provide the current URL alias so the dashboard can edit it.
      $node_data['alias'] = \Drupal::service('path_alias.manager')
        ->getAliasByPath('/node/' . $entity->id(), $entity->get('langcode')->value);
    }

    if ($entity instanceof NodeInterface && $this->moduleHandler->moduleExists('xmlsitemap')) {
      /** @var \Drupal\xmlsitemap\XmlSitemapLinkStorageInterface $link_storage */
      $link_storage = \Drupal::service('xmlsitemap.link_storage');
      $link = $link_storage->load('node', $entity->id());

      // If no link found, create a temporary one to get default values.
      if (!$link) {
        $link = $link_storage->create($entity);
      }

      $node_data['xmlsitemap'] = [
        'status' => $link['status_override'] ? (string) $link['status'] : 'default',
        'priority' => $link['priority_override'] ? number_format($link['priority'], 1) : 'default',
        'changefreq' => (string) $link['changefreq'],
      ];
    }

    return $node_data;
  }

  /**
   * Prepare Banner Data.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The fieldable entity.
   * @param array $node_data
   *   Node data returned to Alpine.
   *
   * @return void
   */
  private function prepareBannerData(FieldableEntityInterface $entity, array &$node_data): void {
    if ($entity->hasField('node_banner_image')) {
      $node_data['node_banner_image'] = $this->prepareMediaData($entity, 'node_banner_image', 'banner.node_banner_image');
    }
    if ($entity->hasField('node_banner_mobile_image')) {
      $node_data['node_banner_mobile_image'] = $this->prepareMediaData($entity, 'node_banner_mobile_image', 'banner.node_banner_mobile_image');
    }
    if ($entity->hasField('node_banner_title')) {
      $node_data['node_banner_title'] = $entity->get('node_banner_title')->value ?? "";
    }
    if ($entity->hasField('node_banner_description')) {
      $node_data['node_banner_description'] = $entity->get('node_banner_description')->value ?? "";
    }
    if ($entity->hasField('node_banner_showbreadcrumb')) {
      $node_data['node_banner_showbreadcrumb'] = $entity->get('node_banner_showbreadcrumb')->value ?? "";
    }
  }

  /**
   * Check tha banner availability.
   *
   * @param $bundle
   *
   * @return array
   */
  public function getBannerConfiguration($bundle) {
    $field_definitions = $this->entityFieldManager->getFieldDefinitions('node', $bundle) ?? [];
    return [
      'enabled' => $this->moduleHandler->moduleExists('vactory_banner'),
      'node_banner_image' => isset($field_definitions['node_banner_image']),
      'node_banner_mobile_image' => isset($field_definitions['node_banner_mobile_image']),
      'node_banner_title' => isset($field_definitions['node_banner_title']),
      'node_banner_description' => isset($field_definitions['node_banner_description']),
      'node_banner_showbreadcrumb' => isset($field_definitions['node_banner_showbreadcrumb']),
    ];
  }

  /**
   * Prepare media data.
   */
  private function prepareMediaData($entity, $field_name, $path, $bundle = 'image') {
    $media_data = NULL;
    $media = $this->loadMediaFromEntityField($entity, $field_name);
    if (!$media instanceof MediaInterface) {
      return $media_data;
    }
    if ($bundle === 'image') {
      if ($media->hasField('field_media_image') && !$media->get('field_media_image')
          ->isEmpty()) {
        $file = $media->get('field_media_image')->entity;
        if ($file instanceof FileInterface) {
          $media_data = [
            'id' => $entity->get($field_name)->target_id,
            'url' => $file->createFileUrl(),
            'path' => $path,
            'key' => -1,
          ];
        }
      }
    }
    if ($bundle === 'remote_video') {
      if ($media->hasField('field_media_oembed_video') && !$media->get('field_media_oembed_video')
          ->isEmpty()) {
        $remote_video = $media->get('field_media_oembed_video')->value;
        if (!empty($remote_video)) {
          $media_data = [
            'id' => $entity->get($field_name)->target_id,
            'url' => $remote_video,
            'path' => $path,
            'key' => -1,
            'name' => $media->get('field_media_oembed_video')
              ->getEntity()
              ->label(),
          ];
        }
      }
    }

    if ($bundle == 'file' || $bundle == 'private_file') {
      $file_field_name = $bundle === 'file' ? 'field_media_file' : 'field_media_file_1';
      if ($media->hasField($file_field_name) && !$media->get($file_field_name)
          ->isEmpty()) {
        $file = $media->get($file_field_name)->entity;
        if ($file instanceof FileInterface) {
          $media_data = [
            'id' => $entity->get($field_name)->target_id,
            'url' => $file->createFileUrl(),
            'path' => $path,
            'key' => -1,
            'name' => $media->label(),
          ];
        }
      }
    }

    return $media_data;
  }

  /**
   * Load media from entity field.
   */
  private function loadMediaFromEntityField(EntityInterface $entity, string $fieldName): ?MediaInterface {
    $target_id = $entity->get($fieldName)->target_id ?? NULL;
    return $target_id ? $this->entityTypeManager->getStorage('media')
      ->load($target_id) : NULL;
  }

  /**
   * Process Vactory page data.
   */
  public function processVactoryPageData($node) {
    $node_data = [];

    // Get node fields.
    $node_data['title'] = $node->getTitle();
    $node_data['summary'] = $node->hasField('node_summary') ? $node->get('node_summary')->value ?? "" : "";
    $node_data['body'] = $node->hasField('node_summary') ? $node->get('node_summary')->value ?? "" : "";

    $this->prepareVactoryParagraphsData($node, $node_data);
    $this->prepareBannerData($node, $node_data);

    $alias = \Drupal::service('path_alias.manager')
      ->getAliasByPath('/node/' . $node->id(), $node->get('langcode')->value);
    $node_data['alias'] = $alias;
    $node_data['status'] = $node->isPublished();

    // Include domain access field values if they exist.
    if ($node->hasField('field_domain_access')) {
      $domain_access = [];
      foreach ($node->get('field_domain_access')->referencedEntities() as $domain) {
        $domain_access[] = $domain->id();
      }
      $node_data['field_domain_access'] = $domain_access;
    }

    if ($node->hasField('field_domain_all_affiliates')) {
      // Return as string '1' or '0' for JavaScript compatibility
      $node_data['field_domain_all_affiliates'] = $node->get('field_domain_all_affiliates')->value ? '1' : '0';
    }

    // Include search exclude field if it exists.
    if ($node->hasField('field_exclude_from_search')) {
      $value = $node->get('field_exclude_from_search')->value;
      $node_data['field_exclude_from_search'] = $value ? 1 : 0;
    }

    // Include XML Sitemap settings if module exists.
    if ($this->moduleHandler->moduleExists('xmlsitemap')) {
      /** @var \Drupal\xmlsitemap\XmlSitemapLinkStorageInterface $link_storage */
      $link_storage = \Drupal::service('xmlsitemap.link_storage');
      $link = $link_storage->load('node', $node->id());

      // If no link found, create a temporary one to get default values.
      if (!$link) {
        $link = $link_storage->create($node);
      }

      $node_data['xmlsitemap'] = [
        'status' => $link['status_override'] ? (string) $link['status'] : 'default',
        'priority' => $link['priority_override'] ? number_format($link['priority'], 1) : 'default',
        'changefreq' => (string) $link['changefreq'],
      ];
    }

    // Include scheduler fields if they exist.
    if ($node->hasField('publish_on')) {
      $publish_on = $node->get('publish_on')->value;
      $node_data['publish_on'] = $publish_on ? date('Y-m-d\TH:i', $publish_on) : '';
    }

    if ($node->hasField('unpublish_on')) {
      $unpublish_on = $node->get('unpublish_on')->value;
      $node_data['unpublish_on'] = $unpublish_on ? date('Y-m-d\TH:i', $unpublish_on) : '';
    }
    $this->prepareSchedulerModerationData($node, $node_data);

    return $node_data;
  }

  /**
   * Prepare vactory paragraphs data.
   */
  private function prepareVactoryParagraphsData($node, &$node_data, $paragraph_field = 'field_vactory_paragraphs') {
    $paragraphs = [];
    $lang = \Drupal::languageManager()->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();
    if ($node->hasField($paragraph_field)) {
      $paragraphsData = $node->get($paragraph_field)->getValue();
      foreach ($paragraphsData as $paragraphData) {
        $paragraph = Paragraph::load($paragraphData['target_id']);
        if ($paragraph->hasTranslation($lang)) {
          $paragraph = $paragraph->getTranslation($lang);
        }
        if (!$paragraph) {
          continue;
        }

        $hex = "";
        $defaultColor = "";
        if ($paragraph->hasField('field_background_color')) {
          $colorField = $paragraph->get('field_background_color');
          // Resolve the field's configured default color in Drupal.
          $default = $colorField->getFieldDefinition()->getDefaultValueLiteral();
          if (!empty($default[0]['color'])) {
            $defaultColor = explode(',', $default[0]['color'])[0];
          }
          if (!$colorField->isEmpty()) {
            $colorRaw = $colorField->first()->get('color')->getString();
            $hex = explode(',', $colorRaw)[0];
          }
          else {
            // No saved value: fall back to the configured default.
            $hex = $defaultColor;
          }
        }

        $image = "";
        $imageID = -1;
        if ($paragraph->hasField('paragraph_background_image') && !$paragraph->get('paragraph_background_image')
            ->isEmpty()) {
          $media = $paragraph->get('paragraph_background_image')->entity;
          if ($media?->hasField('field_media_image') && !$media->get('field_media_image')
              ->isEmpty()) {
            $file = $media->get('field_media_image')->entity;
            $imageID = $media->id();
            if ($file) {
              $image = $this->fileUrlGenerator->generateAbsoluteString($file->getFileUri());
            }
          }
        }

        if ($paragraph->hasField('field_vactory_component') && $paragraph->bundle() == 'vactory_component') {
          $vactoryComponents = $paragraph->field_vactory_component->getValue();
          foreach ($vactoryComponents as $component) {
            $widgetData = Json::decode($component['widget_data']);
            $widgetConfig = \Drupal::service('vactory_dynamic_field.vactory_provider_manager')
              ->loadSettings($component['widget_id']);
            $this->processWidgetData($widgetData, $widgetConfig);
            $widgetId = $component['widget_id'];
            $paragraphs[] = [
              'title' => $paragraph->hasField('field_vactory_title') ? $paragraph->get('field_vactory_title')->value : "",
              'bundle' => $paragraph->bundle(),
              'show_title' => $paragraph->hasField('field_vactory_flag') && $paragraph->get('field_vactory_flag')->value === "1",
              'show_in_anchor_menu' => $paragraph->hasField('field_vactory_flag_2') && $paragraph->get('field_vactory_flag_2')->value === "1",
              'anchor_title' => $paragraph->hasField('field_titre_ancre') ? $paragraph->get('field_titre_ancre')->value : "",
              'spacing' => $paragraph->hasField('container_spacing') ? $paragraph->get('container_spacing')->value : "",
              'pid' => $paragraphData['target_id'],
              'revision_id' => $paragraph->getRevisionId(),
              'widget_id' => $widgetId,
              'widget_data' => $widgetData,
              'widget_config' => $widgetConfig,
              /* start configuration */
              'paragraph_id' => $paragraph->hasField('paragraph_identifier') ? $paragraph->get('paragraph_identifier')->value : "",
              'width' => $paragraph->hasField('paragraph_container') ? $paragraph->get('paragraph_container')->value : "",
              'css_classes' => $paragraph->hasField('paragraph_css_class') ? $paragraph->get('paragraph_css_class')->value : "",
              'color' => $hex,
              'default_color' => $defaultColor,
              'bg_image' => $image,
              'imageID' => $imageID,
              'position_image_x' => $paragraph->hasField('field_position_image_x') ? $paragraph->get('field_position_image_x')->value : "",
              'position_image_y' => $paragraph->hasField('field_position_image_y') ? $paragraph->get('field_position_image_y')->value : "",
              'size_image' => $paragraph->hasField('field_size_image') ? $paragraph->get('field_size_image')->value : "",
              'hide_desktop' => $paragraph->hasField('field_paragraph_hide_lg') ? $paragraph->get('field_paragraph_hide_lg')->value : "",
              'hide_mobile' => $paragraph->hasField('field_paragraph_hide_sm') ? $paragraph->get('field_paragraph_hide_sm')->value : "",
              'enabel_parallax' => $paragraph->hasField('paragraph_background_parallax') ? $paragraph->get('paragraph_background_parallax')->value : "",
              /* end configuration */
            ];
          }
        }

        if ($paragraph->bundle() === 'vactory_paragraph_block') {
          $paragraphs[] = [
            'title' => $paragraph->hasField('field_vactory_title') ? $paragraph->get('field_vactory_title')->value : "",
            'bundle' => $paragraph->bundle(),
            'show_title' => $paragraph->hasField('field_vactory_flag') && $paragraph->get('field_vactory_flag')->value === "1",
            'show_in_anchor_menu' => $paragraph->hasField('field_vactory_flag_2') && $paragraph->get('field_vactory_flag_2')->value === "1",
            'anchor_title' => $paragraph->hasField('field_titre_ancre') ? $paragraph->get('field_titre_ancre')->value : "",
            'spacing' => $paragraph->hasField('container_spacing') ? $paragraph->get('container_spacing')->value : "",
            'pid' => $paragraphData['target_id'],
            'revision_id' => $paragraph->getRevisionId(),
            'screenshot' => \Drupal::service('file_url_generator')
              ->generateAbsoluteString(\Drupal::service('extension.path.resolver')
                  ->getPath('module', 'vactory_dashboard') . '/assets/images/default-screenshot.png'),
            'body' => $paragraph->get('field_vactory_body')->value ?? "",
            'block_id' => $paragraph->get('field_vactory_block')->plugin_id ?? "",
            'block_settings' => $paragraph->get('field_vactory_block')->settings ?? [],
            /* start configuration */
            'paragraph_id' => $paragraph->hasField('paragraph_identifier') ? $paragraph->get('paragraph_identifier')->value : "",
            'width' => $paragraph->hasField('paragraph_container') ? $paragraph->get('paragraph_container')->value : "",
            'css_classes' => $paragraph->hasField('paragraph_css_class') ? $paragraph->get('paragraph_css_class')->value : "",
            'color' => $hex,
            'default_color' => $defaultColor,
            'bg_image' => $image,
            'imageID' => $imageID,
            'position_image_x' => $paragraph->hasField('field_position_image_x') ? $paragraph->get('field_position_image_x')->value : "",
            'position_image_y' => $paragraph->hasField('field_position_image_y') ? $paragraph->get('field_position_image_y')->value : "",
            'size_image' => $paragraph->hasField('field_size_image') ? $paragraph->get('field_size_image')->value : "",
            'hide_desktop' => $paragraph->hasField('field_paragraph_hide_lg') ? $paragraph->get('field_paragraph_hide_lg')->value : "",
            'hide_mobile' => $paragraph->hasField('field_paragraph_hide_sm') ? $paragraph->get('field_paragraph_hide_sm')->value : "",
            'enabel_parallax' => $paragraph->hasField('paragraph_background_parallax') ? $paragraph->get('paragraph_background_parallax')->value : "",
            /* end configuration */
          ];
        }

        if (in_array($paragraph->bundle(), [
          'views_reference',
        ])) {
          $blockID = $paragraph->hasField('field_views_reference') ? $paragraph->get('field_views_reference')
            ->first()
            ?->getValue()['target_id'] : "";
          $paragraphs[] = [
            'id' => $node->id(),
            'block_id' => $blockID,
            'title' => $paragraph->hasField('field_vactory_title') ? $paragraph->get('field_vactory_title')->value : "",
            'display_id' => $paragraph->hasField('field_views_reference') ? $paragraph->get('field_views_reference')
              ->first()
              ?->getValue()['display_id'] : "",
            'displays' => $this->getViewDisplays($blockID),
            'bundle' => $paragraph->bundle(),
            /* start configuration */
            'paragraph_id' => $paragraph->hasField('paragraph_identifier') ? $paragraph->get('paragraph_identifier')->value : "",
            'width' => $paragraph->hasField('paragraph_container') ? $paragraph->get('paragraph_container')->value : "",
            'css_classes' => $paragraph->hasField('paragraph_css_class') ? $paragraph->get('paragraph_css_class')->value : "",
            'color' => $hex,
            'default_color' => $defaultColor,
            'bg_image' => $image,
            'imageID' => $imageID,
            'position_image_x' => $paragraph->hasField('field_position_image_x') ? $paragraph->get('field_position_image_x')->value : "",
            'position_image_y' => $paragraph->hasField('field_position_image_y') ? $paragraph->get('field_position_image_y')->value : "",
            'size_image' => $paragraph->hasField('field_size_image') ? $paragraph->get('field_size_image')->value : "",
            'hide_desktop' => $paragraph->hasField('field_paragraph_hide_lg') ? $paragraph->get('field_paragraph_hide_lg')->value : "",
            'hide_mobile' => $paragraph->hasField('field_paragraph_hide_sm') ? $paragraph->get('field_paragraph_hide_sm')->value : "",
            'enabel_parallax' => $paragraph->hasField('paragraph_background_parallax') ? $paragraph->get('paragraph_background_parallax')->value : "",
            /* end configuration */
            'show_title' => $paragraph->hasField('field_vactory_flag') && $paragraph->get('field_vactory_flag')->value === "1",
            'show_in_anchor_menu' => $paragraph->hasField('field_vactory_flag_2') && $paragraph->get('field_vactory_flag_2')->value === "1",
            'anchor_title' => $paragraph->hasField('field_titre_ancre') ? $paragraph->get('field_titre_ancre')->value : "",
            'spacing' => $paragraph->hasField('container_spacing') ? $paragraph->get('container_spacing')->value : "",
            'pid' => $paragraphData['target_id'],
            'revision_id' => $paragraph->getRevisionId(),
            'screenshot' => \Drupal::service('file_url_generator')
              ->generateAbsoluteString(\Drupal::service('extension.path.resolver')
                  ->getPath('module', 'vactory_dashboard') . '/assets/images/default-screenshot.png'),
          ];
        }

        if (in_array($paragraph->bundle(), [
          'vactory_paragraph_multi_template',
        ])) {
          $paragraphs[] = [
            'id' => $node->id(),
            'title' => $paragraph->hasField('field_vactory_title') ? $paragraph->get('field_vactory_title')->value : "",
            'show_title' => $paragraph->hasField('field_vactory_flag') && $paragraph->get('field_vactory_flag')->value === "1",
            'show_in_anchor_menu' => $paragraph->hasField('field_vactory_flag_2') && $paragraph->get('field_vactory_flag_2')->value === "1",
            'anchor_title' => $paragraph->hasField('field_titre_ancre') ? $paragraph->get('field_titre_ancre')->value : "",
            'spacing' => $paragraph->hasField('container_spacing') ? $paragraph->get('container_spacing')->value : "",
            'display' => $paragraph->hasField('field_multi_paragraph_type') ? $paragraph->get('field_multi_paragraph_type')->value : "",
            'introduction' => $paragraph->hasField('field_paragraph_introduction') ? $paragraph->get('field_paragraph_introduction')->value : "",
            'items' => $this->getReferencedTabs($paragraph),
            'bundle' => $paragraph->bundle(),
            /* start configuration */
            'paragraph_id' => $paragraph->hasField('paragraph_identifier') ? $paragraph->get('paragraph_identifier')->value : "",
            'width' => $paragraph->hasField('paragraph_container') ? $paragraph->get('paragraph_container')->value : "",
            'css_classes' => $paragraph->hasField('paragraph_css_class') ? $paragraph->get('paragraph_css_class')->value : "",
            'color' => $hex,
            'default_color' => $defaultColor,
            'bg_image' => $image,
            'imageID' => $imageID,
            'position_image_x' => $paragraph->hasField('field_position_image_x') ? $paragraph->get('field_position_image_x')->value : "",
            'position_image_y' => $paragraph->hasField('field_position_image_y') ? $paragraph->get('field_position_image_y')->value : "",
            'size_image' => $paragraph->hasField('field_size_image') ? $paragraph->get('field_size_image')->value : "",
            'hide_desktop' => $paragraph->hasField('field_paragraph_hide_lg') ? $paragraph->get('field_paragraph_hide_lg')->value : "",
            'hide_mobile' => $paragraph->hasField('field_paragraph_hide_sm') ? $paragraph->get('field_paragraph_hide_sm')->value : "",
            'enabel_parallax' => $paragraph->hasField('paragraph_background_parallax') ? $paragraph->get('paragraph_background_parallax')->value : "",
            /* end configuration */
            'pid' => $paragraphData['target_id'],
            'revision_id' => $paragraph->getRevisionId(),
            'screenshot' => \Drupal::service('file_url_generator')
              ->generateAbsoluteString(\Drupal::service('extension.path.resolver')
                  ->getPath('module', 'vactory_dashboard') . '/assets/images/default-screenshot.png'),
          ];
        }
      }
    }
    $node_data['paragraphs'] = $paragraphs;
  }

  /**
   * Load referenced tab paragraphs from field_vactory_paragraph_tab.
   *
   * @param \Drupal\paragraphs\Entity\Paragraph $paragraph
   *   The paragraph entity containing the reference field.
   *
   * @return array
   *   An array of referenced tab paragraphs data.
   */
  private function getReferencedTabs($paragraph) {
    $tabs = [];

    if ($paragraph->hasField('field_vactory_paragraph_tab') && !$paragraph->get('field_vactory_paragraph_tab')
        ->isEmpty()) {
      foreach ($paragraph->get('field_vactory_paragraph_tab')
        ->referencedEntities() as $tab_paragraph) {
        // Extract widgets from field_tab_templates
        $widgets = [];
        if ($tab_paragraph->hasField('field_tab_templates') && !$tab_paragraph->get('field_tab_templates')
            ->isEmpty()) {
          foreach ($tab_paragraph->get('field_tab_templates') as $widget_item) {
            $widgets[] = [
              'widget_id' => $widget_item->widget_id ?? NULL,
              'widget_config' => \Drupal::service('vactory_dynamic_field.vactory_provider_manager')
                ->loadSettings($widget_item->widget_id),
              'widget_data' => !empty($widget_item->widget_data) ? json_decode($widget_item->widget_data, TRUE) : NULL,
            ];
          }
        }

        $tabs[] = [
          'title' => $tab_paragraph->get('field_vactory_title')->value ?? NULL,
          'tab_id' => $tab_paragraph->get('paragraph_identifier')->value ?? NULL,
          'widgets' => $widgets,
          'id' => $tab_paragraph->id() ?? NULL,
        ];
      }
    }

    return $tabs;
  }

  /**
   * Prepare vactory paragraphs data.
   */
  private function prepareWysiwygDynamic($node, &$node_data, $fieldName) {
    $paragraphs = [];
    $default_value = $node->get($fieldName)->getValue() ?? [];
    foreach ($default_value as $component) {
      $widgetId = $component['widget_id'];
      $widgetData = Json::decode($component['widget_data']);
      $widgetConfig = \Drupal::service('vactory_dynamic_field.vactory_provider_manager')
        ->loadSettings($widgetId);
      $this->processWidgetData($widgetData, $widgetConfig);
      $paragraphs[] = [
        'bundle' => 'vactory_component',
        'widget_id' => $widgetId,
        'widget_data' => $widgetData,
        'widget_config' => $widgetConfig,
      ];
    }
    $node_data[$fieldName] = $paragraphs;
  }

  /**
   * Find image fields inside a given dynamic field.
   */
  private function findMediaFieldsInDynamicField(array $fields, $type = 'image'): array {
    $mediaFields = [];

    foreach ($fields as $key => $field) {
      if (is_array($field) && isset($field['type']) && $field['type'] === $type) {
        $mediaFields[$key] = $field;
      }
      elseif (is_array($field)) {
        // Recurse into nested fields
        $nested = $this->findMediaFieldsInDynamicField($field, $type);
        if (!empty($nested)) {
          $mediaFields = array_merge($mediaFields, $nested);
        }
      }
    }

    return $mediaFields;
  }

  /**
   * Process widget data to add media URLs.
   *
   * @param array $widgetData
   *   The widget data to process.
   * @param array $widgetConfig
   *   The widget configuration.
   */
  private function processWidgetData(&$widgetData, $widgetConfig) {
    // Get fields with type image.
    $imageFields = $this->findMediaFieldsInDynamicField($widgetConfig);
    $extraFieldsImageFields = array_filter($widgetConfig['extra_fields'] ?? [], function($field) {
      return ($field['type'] ?? "") === 'image';
    });
    $imageFields = array_keys($imageFields);
    $extraFieldsImageFields = array_keys($extraFieldsImageFields);

    // Get fields with type remote_video.
    $remoteVideoFields = $this->findMediaFieldsInDynamicField($widgetConfig, 'remote_video');
    $extraFieldsRemoteVideoFields = array_filter($widgetConfig['extra_fields'] ?? [], function($field) {
      return ($field['type'] ?? "") === 'remote_video';
    });
    $remoteVideoFields = array_keys($remoteVideoFields);
    $extraFieldsRemoteVideoFields = array_keys($extraFieldsRemoteVideoFields);

    // Get fields with type file.
    $fileFields = $this->findMediaFieldsInDynamicField($widgetConfig, 'file');
    $fileRemoteVideoFields = array_filter($widgetConfig['extra_fields'] ?? [], function($field) {
      return ($field['type'] ?? "") === 'file';
    });
    $fileFields = array_keys($fileFields);
    $extraFieldsFileFields = array_keys($fileRemoteVideoFields);

    // Get fields with type url_extended.
    $urlExtendedFields = $this->findMediaFieldsInDynamicField($widgetConfig, 'url_extended');
    $extraFieldsUrlExtendedFields = array_filter($widgetConfig['extra_fields'] ?? [], function($field) {
      return ($field['type'] ?? "") === 'url_extended';
    });
    $urlExtendedFields = array_keys($urlExtendedFields);
    $extraFieldsUrlExtendedFields = array_keys($extraFieldsUrlExtendedFields);

    // Get fields with type entity_autocomplete.
    $entityAutocompleteFields = $this->findMediaFieldsInDynamicField($widgetConfig, 'entity_autocomplete');
    $extraFieldsEntityAutocompleteFields = array_filter($widgetConfig['extra_fields'] ?? [], function($field) {
      return ($field['type'] ?? "") === 'entity_autocomplete';
    });
    $entityAutocompleteFields = array_keys($entityAutocompleteFields);
    $extraFieldsEntityAutocompleteFields = array_keys($extraFieldsEntityAutocompleteFields);

    // Process extra fields image fields.
    if (array_key_exists('extra_field', $widgetData ?? []) && $widgetData['extra_field']) {
      $this->handleExtraFieldsImageType($widgetData, $extraFieldsImageFields);
      $this->handleExtraFieldsRemoteVideoType($widgetData, $extraFieldsRemoteVideoFields);
      $this->handleExtraFieldsFileType($widgetData, $extraFieldsFileFields);
      $this->handleExtraFieldsUrlExtendedType($widgetData, $extraFieldsUrlExtendedFields);
      $this->handleExtraFieldsEntityAutocompleteType($widgetData, $extraFieldsEntityAutocompleteFields);
    }
    // Process each numeric key (0, 1, etc.) in widgetData.
    $this->handleNonExtraFieldsImageType($widgetData, $imageFields);
    $this->handleNonExtraFieldsRemoteVideoType($widgetData, $remoteVideoFields);
    $this->handleNonExtraFieldsFileType($widgetData, $fileFields);
    $this->handleNonExtraFieldsUrlExtendedType($widgetData, $urlExtendedFields);
    $this->handleNonExtraFieldsEntityAutocompleteType($widgetData, $entityAutocompleteFields);
  }

  /**
   * Hanlde extra fields for image type.
   */
  private function handleExtraFieldsImageType(&$widgetData, $extraFieldsImageFields) {
    $extra_fields = &$widgetData['extra_field'];
    foreach ($extra_fields ?? [] as $key => &$item) {
      foreach ($extraFieldsImageFields as $fieldName) {
        if ($key === $fieldName) {
          $randomKey = array_key_first($item ?? []);
          if ($randomKey && isset($item[$randomKey]['selection'][0]['target_id'])) {
            $mediaId = $item[$randomKey]['selection'][0]['target_id'];
            // Load the media entity.
            /** @var \Drupal\media\Entity\Media $media */
            $media = $this->entityTypeManager->getStorage('media')
              ->load($mediaId);
            if ($media instanceof MediaInterface) {
              // Get the file URL.
              $url = '';
              if ($media->hasField('field_media_image') && !$media->get('field_media_image')
                  ->isEmpty()) {
                /** @var \Drupal\file\Entity\File $file */
                $file = $media->get('field_media_image')->entity;
                if ($file instanceof FileInterface) {
                  $url = $file->createFileUrl();
                }
              }

              // Add the URL to the image data.
              $extra_fields[$key][$randomKey]['selection'][0]['url'] = $url;
            }
          }
        }
      }
    }
  }

  /**
   * Handle non extra fields for image type.
   */
  private function handleNonExtraFieldsImageType(&$widgetData, $imageFields) {
    foreach ($widgetData ?? [] as $key => &$item) {
      // Skip non-numeric keys like 'extra_field' and 'pending_content'.
      if (!is_numeric($key)) {
        continue;
      }

      // Process each image field in the item.
      foreach ($item as $skey => $subitem) {
        foreach ($imageFields as $fieldName) {
          $container = str_starts_with($skey, 'group_') ? $item[$skey] : $item;
          $parentKey = str_starts_with($skey, 'group_') ? $skey : NULL;

          // Check if image field exists in the current container
          if (isset($container[$fieldName]) && is_array($container[$fieldName])) {
            $randomKey = array_key_first($container[$fieldName]);

            if ($randomKey && isset($container[$fieldName][$randomKey]['selection'][0]['target_id'])) {
              $mediaId = $container[$fieldName][$randomKey]['selection'][0]['target_id'];
              // Load the media entity.
              /** @var \Drupal\media\Entity\Media $media */
              $media = $this->entityTypeManager->getStorage('media')
                ->load($mediaId);
              if ($media instanceof MediaInterface) {
                $url = '';
                if (
                  $media->hasField('field_media_image') &&
                  !$media->get('field_media_image')->isEmpty()
                ) {
                  /** @var \Drupal\file\Entity\File $file */
                  $file = $media->get('field_media_image')->entity;
                  if ($file instanceof FileInterface) {
                    $url = $file->createFileUrl();
                  }
                }

                // Apply URL update depending on whether it's grouped or not
                if ($parentKey) {
                  $item[$parentKey][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$parentKey][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                }
                else {
                  $item[$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                }
              }
            }
          }
        }
      }
    }
  }

  /**
   * Hanlde extra fields for file type.
   */
  private function handleExtraFieldsfileType(&$widgetData, $extraFieldsFileFields) {
    $extra_fields = &$widgetData['extra_field'];
    foreach ($extra_fields ?? [] as $key => &$item) {
      foreach ($extraFieldsFileFields as $fieldName) {
        if ($key === $fieldName) {
          $randomKey = array_key_first($item ?? []);
          if ($randomKey && isset($item[$randomKey]['selection'][0]['target_id'])) {
            $mediaId = $item[$randomKey]['selection'][0]['target_id'];
            // Load the media entity.
            /** @var \Drupal\media\Entity\Media $media */
            $media = $this->entityTypeManager->getStorage('media')
              ->load($mediaId);
            if ($media instanceof MediaInterface) {
              // Get the file URL.
              $url = '';
              if ($media->hasField('field_media_file') && !$media->get('field_media_file')
                  ->isEmpty()) {
                /** @var \Drupal\file\Entity\File $file */
                $file = $media->get('field_media_file')->entity;
                if ($file instanceof FileInterface) {
                  $url = $file->createFileUrl();
                }
              }

              // Add the URL to the image data.
              $extra_fields[$key][$randomKey]['selection'][0]['url'] = $url;
              $extra_fields[$key][$randomKey]['selection'][0]['name'] = $media->label();
              $widgetData[$key][$randomKey]['selection'][0]['url'] = $url;
              $widgetData[$key][$randomKey]['selection'][0]['name'] = $media->label();
            }
          }
        }
      }
    }
  }

  /**
   * Handle non extra fields for file type.
   */
  private function handleNonExtraFieldsfileType(&$widgetData, $fileFields) {
    foreach ($widgetData ?? [] as $key => &$item) {
      // Skip non-numeric keys like 'extra_field' and 'pending_content'.
      if (!is_numeric($key)) {
        continue;
      }

      // Process each image field in the item.
      foreach ($item as $skey => $subitem) {
        foreach ($fileFields as $fieldName) {
          $container = str_starts_with($skey, 'group_') ? $item[$skey] : $item;
          $parentKey = str_starts_with($skey, 'group_') ? $skey : NULL;

          // Check if image field exists in the current container
          if (isset($container[$fieldName]) && is_array($container[$fieldName])) {
            $randomKey = array_key_first($container[$fieldName]);

            if ($randomKey && isset($container[$fieldName][$randomKey]['selection'][0]['target_id'])) {
              $mediaId = $container[$fieldName][$randomKey]['selection'][0]['target_id'];
              // Load the media entity.
              /** @var \Drupal\media\Entity\Media $media */
              $media = $this->entityTypeManager->getStorage('media')
                ->load($mediaId);
              if ($media instanceof MediaInterface) {
                $url = '';
                if (
                  $media->hasField('field_media_file') &&
                  !$media->get('field_media_file')->isEmpty()
                ) {
                  /** @var \Drupal\file\Entity\File $file */
                  $file = $media->get('field_media_file')->entity;
                  if ($file instanceof FileInterface) {
                    $url = $file->createFileUrl();
                  }
                }

                // Apply URL update depending on whether it's grouped or not
                if ($parentKey) {
                  $item[$parentKey][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $item[$parentKey][$fieldName][$randomKey]['selection'][0]['name'] = $media->label();
                  $widgetData[$key][$parentKey][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$parentKey][$fieldName][$randomKey]['selection'][0]['name'] = $media->label();
                }
                else {
                  $item[$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $item[$fieldName][$randomKey]['selection'][0]['name'] = $media->label();
                  $widgetData[$key][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$fieldName][$randomKey]['selection'][0]['name'] = $media->label();
                }
              }
            }
          }
        }
      }
    }
  }

  /**
   * Handle extra fields for remote video type.
   */
  private function handleExtraFieldsRemoteVideoType(&$widgetData, $extraFieldsRemoteVideoFields) {
    $extra_fields = &$widgetData['extra_field'];
    foreach ($extra_fields ?? [] as $key => &$item) {
      foreach ($extraFieldsRemoteVideoFields as $fieldName) {
        if ($key === $fieldName) {
          $randomKey = array_key_first($item ?? []);
          if ($randomKey && isset($item[$randomKey]['selection'][0]['target_id'])) {
            $mediaId = $item[$randomKey]['selection'][0]['target_id'];
            // Load the media entity.
            /** @var \Drupal\media\Entity\Media $media */
            $media = $this->entityTypeManager->getStorage('media')
              ->load($mediaId);
            if ($media instanceof MediaInterface) {
              // Get the file URL.
              if ($media->hasField('field_media_oembed_video') && !$media->get('field_media_oembed_video')
                  ->isEmpty()) {
                $extra_fields[$key][$randomKey]['selection'][0]['url'] = $media->get('field_media_oembed_video')->value;
                $extra_fields[$key][$randomKey]['selection'][0]['name'] = $media->get('field_media_oembed_video')
                  ->getEntity()
                  ->label();
              }
            }
          }
        }
      }
    }
  }

  /**
   * Handle non extra fields for remote video type.
   */
  private function handleNonExtraFieldsRemoteVideoType(&$widgetData, $remoteVideoFields) {
    foreach ($widgetData ?? [] as $key => &$item) {
      // Skip non-numeric keys like 'extra_field' and 'pending_content'.
      if (!is_numeric($key)) {
        continue;
      }

      // Process each image field in the item.
      foreach ($item as $skey => $subitem) {
        foreach ($remoteVideoFields as $fieldName) {
          $container = str_starts_with($skey, 'group_') ? $item[$skey] : $item;
          $parentKey = str_starts_with($skey, 'group_') ? $skey : NULL;

          // Check if image field exists in the current container
          if (isset($container[$fieldName]) && is_array($container[$fieldName])) {
            $randomKey = array_key_first($container[$fieldName]);

            if ($randomKey && isset($container[$fieldName][$randomKey]['selection'][0]['target_id'])) {
              $mediaId = $container[$fieldName][$randomKey]['selection'][0]['target_id'];
              // Load the media entity.
              /** @var \Drupal\media\Entity\Media $media */
              $media = $this->entityTypeManager->getStorage('media')
                ->load($mediaId);
              if ($media instanceof MediaInterface) {
                $url = '';
                if (
                  $media->hasField('field_media_oembed_video') &&
                  !$media->get('field_media_oembed_video')->isEmpty()
                ) {
                  $url = $media->get('field_media_oembed_video')->value;
                }

                // Apply URL update depending on whether it's grouped or not
                if ($parentKey) {
                  $item[$parentKey][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$parentKey][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$parentKey][$fieldName][$randomKey]['selection'][0]['name'] = $media->get('field_media_oembed_video')
                    ->getEntity()
                    ->label();
                }
                else {
                  $item[$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$fieldName][$randomKey]['selection'][0]['url'] = $url;
                  $widgetData[$key][$fieldName][$randomKey]['selection'][0]['name'] = $media->get('field_media_oembed_video')
                    ->getEntity()
                    ->label();
                }
              }
            }
          }
        }
      }
    }
  }

  /**
   * Handle extra fields for url_extended type.
   * url_extended is stored directly as { url: '...', title: '...', attributes: {...} }
   */
  private function handleExtraFieldsUrlExtendedType(&$widgetData, $extraFieldsUrlExtendedFields) {
    if (!isset($widgetData['extra_field']) || !is_array($widgetData['extra_field'])) {
      return;
    }
    $extra_fields = &$widgetData['extra_field'];
    foreach ($extra_fields as $key => &$item) {
      // Non-group extra fields
      if (in_array($key, $extraFieldsUrlExtendedFields) && is_array($item)) {
        // Data is already in the right format { url, title, attributes }
        $extra_fields[$key] = [
          'url' => $item['url'] ?? '',
          'title' => $item['title'] ?? '',
          'attributes' => $item['attributes'] ?? [],
        ];
      }
      // Group extra fields
      elseif (str_starts_with($key, 'group_') && is_array($item)) {
        foreach ($item as $subKey => &$subItem) {
          if (in_array($subKey, $extraFieldsUrlExtendedFields) && is_array($subItem)) {
            $extra_fields[$key][$subKey] = [
              'url' => $subItem['url'] ?? '',
              'title' => $subItem['title'] ?? '',
              'attributes' => $subItem['attributes'] ?? [],
            ];
          }
        }
      }
    }
  }

  /**
   * Handle non extra fields for url_extended type.
   * url_extended is stored directly as { url: '...', title: '...', attributes: {...} }
   */
  private function handleNonExtraFieldsUrlExtendedType(&$widgetData, $urlExtendedFields) {
    foreach ($widgetData ?? [] as $key => &$item) {
      // Skip non-numeric keys like 'extra_field' and 'pending_content'.
      if (!is_numeric($key) || !is_array($item)) {
        continue;
      }

      foreach ($item as $fieldName => &$fieldValue) {
        // Handle grouped fields
        if (str_starts_with($fieldName, 'group_') && is_array($fieldValue)) {
          foreach ($fieldValue as $subFieldName => &$subFieldValue) {
            if (in_array($subFieldName, $urlExtendedFields) && is_array($subFieldValue)) {
              $widgetData[$key][$fieldName][$subFieldName] = [
                'url' => $subFieldValue['url'] ?? '',
                'title' => $subFieldValue['title'] ?? '',
                'attributes' => $subFieldValue['attributes'] ?? [],
              ];
            }
          }
        }
        // Handle non-grouped fields
        elseif (in_array($fieldName, $urlExtendedFields) && is_array($fieldValue)) {
          $widgetData[$key][$fieldName] = [
            'url' => $fieldValue['url'] ?? '',
            'title' => $fieldValue['title'] ?? '',
            'attributes' => $fieldValue['attributes'] ?? [],
          ];
        }
      }
    }
  }

  /**
   * Handle extra fields for entity_autocomplete type.
   * entity_autocomplete is stored as just the entity ID (number or string).
   */
  private function handleExtraFieldsEntityAutocompleteType(&$widgetData, $extraFieldsEntityAutocompleteFields) {
    if (!isset($widgetData['extra_field']) || !is_array($widgetData['extra_field'])) {
      return;
    }
    $extra_fields = &$widgetData['extra_field'];
    
    foreach ($extra_fields as $key => &$item) {
      // Non-group extra fields
      if (in_array($key, $extraFieldsEntityAutocompleteFields)) {
        // Value is just the entity ID
        $targetId = is_array($item) ? ($item['target_id'] ?? NULL) : $item;
        if ($targetId) {
          $entity = $this->entityTypeManager->getStorage('node')->load($targetId);
          $extra_fields[$key] = [
            'target_id' => (string) $targetId,
            'title' => $entity ? $entity->label() : 'Node #' . $targetId,
          ];
        }
      }
      // Group extra fields
      elseif (str_starts_with($key, 'group_') && is_array($item)) {
        foreach ($item as $subKey => &$subItem) {
          if (in_array($subKey, $extraFieldsEntityAutocompleteFields)) {
            $targetId = is_array($subItem) ? ($subItem['target_id'] ?? NULL) : $subItem;
            if ($targetId) {
              $entity = $this->entityTypeManager->getStorage('node')->load($targetId);
              $extra_fields[$key][$subKey] = [
                'target_id' => (string) $targetId,
                'title' => $entity ? $entity->label() : 'Node #' . $targetId,
              ];
            }
          }
        }
      }
    }
  }

  /**
   * Prepare widget data for saving by converting dashboard format to Drupal format.
   *
   * @param array $widgetData
   *   The widget data from the dashboard.
   * @param string $widgetId
   *   The widget ID.
   *
   * @return array
   *   The prepared widget data.
   */
  private function prepareWidgetDataForSave($widgetData, $widgetId) {
    $widgetConfig = \Drupal::service('vactory_dynamic_field.vactory_provider_manager')
      ->loadSettings($widgetId);

    // Get fields with type url_extended (stored directly, no conversion needed for url_extended).
    // url_extended is stored as { url, title, attributes } - same format as dashboard.

    // Get fields with type entity_autocomplete (need to convert { target_id, title } back to just target_id).
    $entityAutocompleteFields = $this->findMediaFieldsInDynamicField($widgetConfig, 'entity_autocomplete');
    $extraFieldsEntityAutocompleteFields = array_filter($widgetConfig['extra_fields'] ?? [], function($field) {
      return ($field['type'] ?? "") === 'entity_autocomplete';
    });
    $entityAutocompleteFields = array_keys($entityAutocompleteFields);
    $extraFieldsEntityAutocompleteFields = array_keys($extraFieldsEntityAutocompleteFields);

    // Process extra fields
    if (isset($widgetData['extra_field']) && is_array($widgetData['extra_field'])) {
      foreach ($widgetData['extra_field'] as $key => &$value) {
        // Convert entity_autocomplete from dashboard format { target_id, title } to Drupal format (just target_id)
        if (in_array($key, $extraFieldsEntityAutocompleteFields) && is_array($value) && isset($value['target_id'])) {
          $value = $value['target_id'];
        }
        // Handle group extra fields
        elseif (str_starts_with($key, 'group_') && is_array($value)) {
          foreach ($value as $subKey => &$subValue) {
            if (in_array($subKey, $extraFieldsEntityAutocompleteFields) && is_array($subValue) && isset($subValue['target_id'])) {
              $widgetData['extra_field'][$key][$subKey] = $subValue['target_id'];
            }
          }
        }
      }
    }

    // Process items (numeric keys)
    foreach ($widgetData as $key => &$item) {
      if (!is_numeric($key) || !is_array($item)) {
        continue;
      }

      foreach ($item as $fieldName => &$fieldValue) {
        // Handle grouped fields
        if (str_starts_with($fieldName, 'group_') && is_array($fieldValue)) {
          foreach ($fieldValue as $subFieldName => &$subFieldValue) {
            $this->convertFieldForSave($subFieldValue, $subFieldName, $entityAutocompleteFields);
          }
        }
        else {
          $this->convertFieldForSave($fieldValue, $fieldName, $entityAutocompleteFields);
        }
      }
    }

    return $widgetData;
  }

  /**
   * Convert a single field value for saving.
   */
  private function convertFieldForSave(&$fieldValue, $fieldName, $entityAutocompleteFields) {
    // Convert entity_autocomplete from dashboard format { target_id, title } to Drupal format (just target_id)
    if (in_array($fieldName, $entityAutocompleteFields) && is_array($fieldValue) && isset($fieldValue['target_id'])) {
      $fieldValue = $fieldValue['target_id'];
    }
  }

  /**
   * Handle non extra fields for entity_autocomplete type.
   * entity_autocomplete is stored as just the entity ID (number or string).
   */
  private function handleNonExtraFieldsEntityAutocompleteType(&$widgetData, $entityAutocompleteFields) {
    foreach ($widgetData ?? [] as $key => &$item) {
      // Skip non-numeric keys like 'extra_field' and 'pending_content'.
      if (!is_numeric($key) || !is_array($item)) {
        continue;
      }

      foreach ($item as $fieldName => &$fieldValue) {
        // Handle grouped fields
        if (str_starts_with($fieldName, 'group_') && is_array($fieldValue)) {
          foreach ($fieldValue as $subFieldName => &$subFieldValue) {
            if (in_array($subFieldName, $entityAutocompleteFields)) {
              // Value is just the entity ID
              $targetId = is_array($subFieldValue) ? ($subFieldValue['target_id'] ?? NULL) : $subFieldValue;
              if ($targetId) {
                $entity = $this->entityTypeManager->getStorage('node')->load($targetId);
                $widgetData[$key][$fieldName][$subFieldName] = [
                  'target_id' => (string) $targetId,
                  'title' => $entity ? $entity->label() : 'Node #' . $targetId,
                ];
              }
            }
          }
        }
        // Handle non-grouped fields
        elseif (in_array($fieldName, $entityAutocompleteFields)) {
          // Value is just the entity ID
          $targetId = is_array($fieldValue) ? ($fieldValue['target_id'] ?? NULL) : $fieldValue;
          if ($targetId) {
            $entity = $this->entityTypeManager->getStorage('node')->load($targetId);
            $widgetData[$key][$fieldName] = [
              'target_id' => (string) $targetId,
              'title' => $entity ? $entity->label() : 'Node #' . $targetId,
            ];
          }
        }
      }
    }
  }

  /**
   * Get bundle fields information.
   *
   * @param string $bundle
   *   The bundle name.
   *
   * @return array
   *   Array of field definitions with their settings.
   */
  public function getBundleFields($bundle, $countActiveLangs = 0, $type = 'node') {
    $fields = $this->entityFieldManager->getFieldDefinitions($type, $bundle);
    $field_definitions = [];

    $form_mode = 'default';
    $form_display = \Drupal::service('entity_display.repository')
      ->getFormDisplay($type, $bundle, $form_mode);

    $components = $form_display->getComponents();
    $field_groups = $this->extractFieldGroups($form_display);

    uasort($components, function($a, $b) {
      return ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0);
    });

    $skipped_fields = DashboardConstants::SKIPPED_FIELDS;
    $context = ['entity_type' => $type, 'bundle' => $bundle];
    $this->moduleHandler->alter('dashboard_form_skipped_fields', $skipped_fields, $context);

    foreach ($components as $field_name => $component) {
      // Skip technical/system fields.
      if (!isset($fields[$field_name]) || in_array($field_name, $skipped_fields)) {
        continue;
      }

      $field_definition = $fields[$field_name];
      $field_type = $field_definition->getType();
      $field_settings = $field_definition->getSettings();
      $cardinality = $field_definition->getFieldStorageDefinition()
        ->getCardinality();
      $field_required = $field_definition->isRequired();
      $field_label = $field_definition->getLabel();
      $field_description = $field_definition->getDescription();

      $field_info = [
        'name' => $field_name,
        'type' => $field_type,
        'label' => $field_label,
        'required' => $field_required,
        'settings' => $field_settings,
        'description' => $field_description,
      ];

      // Continue with your custom logic...
      switch ($field_type) {
        case 'entity_reference':
          $field_info['target_type'] = $field_settings['target_type'];
          if ($field_settings['target_type'] === 'taxonomy_term' || $field_settings['target_type'] === 'user' || $field_settings['target_type'] === 'node' || $field_settings['target_type'] === 'domain') {
            $component = $form_display->getComponent($field_name);
            if ($component) {
              $widget_type = $component['type'];
              if ($widget_type === 'entity_reference_autocomplete') {
                $field_info['type'] = 'autocomplete';
              }
              elseif ($widget_type === 'options_select') {
                $field_info['type'] = 'select';
              }
              elseif ($widget_type === 'options_buttons' || $widget_type === 'options_checkboxes') {
                // Choix dynamique selon cardinalité
                if ($cardinality == -1) {
                  $field_info['type'] = 'checkboxes';
                }
                else {
                  $field_info['type'] = 'radios';
                }
              }
            }
            $field_info['multiple'] = $cardinality == -1;
            $field_info['options'] = $this->load_entity_reference_options($field_info);
          }
          if ($field_settings['target_type'] === 'media') {
            $target_bundles = $field_settings['handler_settings']['target_bundles'] ?? [];
            $media_bundle = reset($target_bundles);
            $field_info['type'] = $media_bundle;

            $source_field_map = [
              'image' => 'field_media_image',
              'file' => 'field_media_file',
              'private_file' => 'field_media_file_1',
            ];
            $source_field_name = $source_field_map[$media_bundle] ?? NULL;
            if ($source_field_name) {
              $media_field_definitions = $this->entityFieldManager->getFieldDefinitions('media', $media_bundle);
              if (isset($media_field_definitions[$source_field_name])) {
                $media_field_settings = $media_field_definitions[$source_field_name]->getSettings();
                $field_info['file_extensions'] = $media_field_settings['file_extensions'] ?? '';
                $field_info['max_filesize'] = $media_field_settings['max_filesize'] ?? '';
                if (empty($field_info['max_filesize'])) {
                  $field_info['max_filesize'] = \Drupal\Core\StringTranslation\ByteSizeMarkup::create(\Drupal\Component\Utility\Environment::getUploadMaxSize());
                }
              }
            }
          }
          break;

        case 'list_string':
          $field_info['type'] = 'select';
          $field_info['multiple'] = $cardinality == -1;
          $field_info['options'] = $field_definition->getSettings()['allowed_values'] ?? [];
          break;

        case 'text_with_summary':
        case 'text_long':
          $field_info['format'] = 'full_html';
          $field_info['type'] = 'text_with_summary';
          $form = \Drupal::formBuilder()
            ->getForm('Drupal\vactory_dashboard\Form\CkeditorFieldForm', $field_name);
          $field_info['textFormatField'] = \Drupal::service('renderer')
            ->render($form);
          break;

        case 'field_cross_content':
          // Filled per node with the selected titles only, see
          // attachCrossContentOptions().
          $field_info['options'] = [];
          $field_info['multiple'] = TRUE;
          break;

        case 'daterange':
          $field_info['type'] = 'daterange';
          $field_info['multiple'] = FALSE;
          $field_info['datetime_type'] = $field_definition->getSettings()['datetime_type'] ?? 'date';
          break;

        case 'vactory_quiz_question':
          $field_info['type'] = 'vactory_quiz_question';
          $field_info['multiple'] = $cardinality == -1;
          break;


        case 'integer':
          $field_info['type'] = 'integer';
          $field_info['multiple'] = FALSE;
          $field_info['min'] = $field_settings['min'] ?? NULL;
          $field_info['max'] = $field_settings['max'] ?? NULL;
          $field_info['prefix'] = $field_settings['prefix'] ?? '';
          $field_info['suffix'] = $field_settings['suffix'] ?? '';
          // Get default value if exists
          $default_value = $field_definition->getDefaultValueLiteral();
          if (!empty($default_value) && isset($default_value[0]['value'])) {
            $field_info['default_value'] = $default_value[0]['value'];
          }
          break;

        case 'float':
        case 'decimal':
          $field_info['type'] = 'float';
          $field_info['multiple'] = FALSE;
          $field_info['min'] = $field_settings['min'] ?? NULL;
          $field_info['max'] = $field_settings['max'] ?? NULL;
          $field_info['prefix'] = $field_settings['prefix'] ?? '';
          $field_info['suffix'] = $field_settings['suffix'] ?? '';
          $field_info['scale'] = $field_settings['scale'] ?? 2;
          // Get default value if exists
          $default_value = $field_definition->getDefaultValueLiteral();
          if (!empty($default_value) && isset($default_value[0]['value'])) {
            $field_info['default_value'] = $default_value[0]['value'];
          }
          break;

        case 'image':
          $field_info['type'] = 'image';
          $field_info['multiple'] = $cardinality == -1;
          $field_info['max_filesize'] = $field_settings['max_filesize'] ?? '';
          $field_info['max_resolution'] = $field_settings['max_resolution'] ?? '';
          $field_info['min_resolution'] = $field_settings['min_resolution'] ?? '';
          $field_info['file_extensions'] = $field_settings['file_extensions'] ?? 'png gif jpg jpeg';
          $field_info['alt_field'] = $field_settings['alt_field'] ?? TRUE;
          $field_info['alt_field_required'] = ($field_settings['alt_field_required'] ?? TRUE) && $field_required;
          $field_info['title_field'] = $field_settings['title_field'] ?? FALSE;
          $field_info['title_field_required'] = $field_settings['title_field_required'] ?? FALSE;
          break;

        case 'string':
          $field_info['type'] = 'string';
          $field_info['multiple'] = $cardinality == -1 || $cardinality > 1;
          $field_info['maxlength'] = $field_settings['max_length'] ?? 255;
          break;

        case 'link':
          $field_info['type'] = 'link';
          $component = $form_display->getComponent($field_name);
          $field_info['link_type'] = $field_settings['link_type'] ?? 17;
          if ($component && $component['type'] === 'link_attributes') {
            $field_info['widget_type'] = 'link_attributes';
            $enabled_attributes = $component['settings']['enabled_attributes'] ?? [];
            // Filter only enabled attributes.
            $field_info['enabled_attributes'] = array_keys(array_filter($enabled_attributes));
            // Get widget_default_open setting (expanded, closed, expandIfValuesSet).
            $field_info['widget_default_open'] = $component['settings']['widget_default_open'] ?? 'closed';
          }
          else {
            $field_info['widget_type'] = 'link_default';
            $field_info['enabled_attributes'] = [];
            $field_info['widget_default_open'] = 'closed';
          }
          break;

        case 'entity_reference_hierarchy':
          $field_info['target_type'] = $field_settings['target_type'];
          $field_info['type'] = 'autocomplete';
          $field_info['multiple'] = $cardinality == -1;
          $field_info['options'] = $this->load_entity_reference_options($field_info);
          break;

        case 'social_media_links_field':
          $field_info['type'] = 'social_media_links_field';
          $field_info['multiple'] = $cardinality == -1 || $cardinality > 1;
          $component = $form_display->getComponent($field_name);
          $field_info['widget_type'] = $component['type'] ?? 'social_media_links_field_default';
          $platforms = [];
          $platform_settings = $field_settings['platforms'] ?? [];
          $all_platforms = \Drupal::service('plugin.manager.social_media_links.platform')
            ->getPlatformsSortedByWeight(['platforms' => $platform_settings]);
          foreach ($all_platforms as $platform_id => $platform) {
            $enabled = $platform_settings[$platform_id]['enabled'] ?? FALSE;
            if ($enabled || empty($platform_settings)) {
              $platforms[$platform_id] = [
                'label'  => $platform['name']->render(),
                'prefix' => $platform['instance']->getUrlPrefix(),
                'suffix' => $platform['instance']->getUrlSuffix(),
              ];
            }
          }
          $field_info['platforms'] = $platforms;
          break;

        case 'boolean':
          $field_info['type'] = 'boolean';
          break;

        case 'colorapi_color_field':
          $field_info['type'] = 'colorapi_color_field';
          // Get default color defined on the field in Drupal.
          $default_value = $field_definition->getDefaultValueLiteral();
          if (!empty($default_value[0]['color'])) {
            $field_info['default_value'] = [
              'color' => [
                'hexadecimal' => $default_value[0]['color'],
              ],
            ];
          }
          break;

        case 'block_field':
          $field_info['type'] = 'block_field';
          $field_info['multiple'] = $cardinality == -1 || $cardinality > 1;
          $field_info['options'] = $this->getBlockFieldOptions($field_settings, $field_definition);
          $field_info['options_grouped'] = $this->getBlockFieldOptions($field_settings, $field_definition, [], TRUE);
          break;
      }

      // Handle search_api_exclude_entity field type
      if ($field_type === 'search_api_exclude_entity') {
        $field_info['type'] = 'boolean';
        $field_info['multiple'] = FALSE;
        $component = $form_display->getComponent($field_name);
        if ($component && isset($component['settings']['field_label'])) {
          $field_info['label'] = $component['settings']['field_label'];
        }
      }

      $field_info['is_translatable'] = $countActiveLangs === 0 || $field_definition->isTranslatable();
      $field_definitions[$field_name] = $field_info;
    }

    $groups = $field_groups['field_groups'];
    foreach ($groups as $group_name => $group_config) {
      $children = $group_config['children'] ?? [];
      foreach ($children as $child_field_name) {
        if (isset($field_definitions[$child_field_name])) {
          $field_definitions[$child_field_name]['group'] = $group_name;
          $field_definitions[$child_field_name]['group_label'] = $group_config['label'] ?? $group_name;
          $field_definitions[$child_field_name]['group_description'] = $group_config['description'] ?? '';
          $field_definitions[$child_field_name]['group_format_type'] = $group_config['format_type'] ?? 'fieldset';
          $field_definitions[$child_field_name]['group_format_settings'] = $group_config['format_settings'] ?? [];
        }
      }
    }
    return $field_definitions;
  }

  /**
   * Extract field group information from form display third-party settings.
   *
   * @param \Drupal\Core\Entity\Display\EntityFormDisplayInterface $form_display
   *
   * @return array
   *   Structured field group data
   *
   */
  private function extractFieldGroups($form_display) {
    $result = [
      'field_groups' => [],
    ];

    if (!$form_display) {
      return $result;
    }

    // Get field_group data from third-party settings
    // field_group module stores its configuration in third-party settings
    $field_groups = $form_display->getThirdPartySettings('field_group');
    if (empty($field_groups)) {
      return $result;
    }

    // Process each field group
    foreach ($field_groups as $group_name => $group_config) {
      $result['field_groups'][$group_name] = [
        'label' => $group_config['label'] ?? $group_name,
        'type' => $group_config['format_type'] ?? 'fieldset',
        'weight' => $group_config['weight'] ?? 0,
        'children' => $group_config['children'] ?? [],
        'description' => $group_config['format_settings']['description'] ?? '',
        'format_type' => $group_config['format_type'] ?? 'fieldset',
        'format_settings' => $group_config['format_settings'] ?? [],
        'region' => $group_config['region'] ?? 'content',
      ];
    }

    // Sort groups by weight
    uasort($result['field_groups'], function($a, $b) {
      return ($a['weight'] ?? 0) <=> ($b['weight'] ?? 0);
    });

    return $result;
  }

  /**
   * Builds an ordered render layout that mirrors the form display field groups.
   *
   * Returns a flat, weight-ordered list where each entry is either a single
   * field or a group wrapping its child fields, so the dashboard can render
   * grouped fields (e.g. "Background image & Couleur de fond") like Drupal.
   *
   * @param array $fields
   *   The fields keyed by machine name (as returned by getBundleFields()).
   * @param string $bundle
   *   The bundle machine name.
   * @param string $type
   *   The entity type id (e.g. 'block_content').
   *
   * @return array
   *   Ordered list of ['type' => 'field', 'name' => ...] or
   *   ['type' => 'group', 'label' => ..., 'children' => [field names]].
   */
  public function buildFieldLayout(array $fields, $bundle, $type = 'node') {
    $form_display = \Drupal::service('entity_display.repository')
      ->getFormDisplay($type, $bundle, 'default');
    $groups = $form_display->getThirdPartySettings('field_group');

    // Map each field name to the group that owns it, keeping group metadata.
    $field_to_group = [];
    foreach ($groups as $group_name => $group) {
      foreach (($group['children'] ?? []) as $child) {
        $field_to_group[$child] = $group_name;
      }
    }

    $layout = [];
    $emitted_groups = [];
    foreach ($fields as $field_name => $field_info) {
      $group_name = $field_to_group[$field_name] ?? NULL;

      // Ungrouped field: emit as-is in its weight position.
      if ($group_name === NULL || !isset($groups[$group_name])) {
        $layout[] = ['type' => 'field', 'name' => $field_name];
        continue;
      }

      // Grouped field: emit the whole group at the position of its first
      // visible child, preserving the field (weight) order for the children.
      if (isset($emitted_groups[$group_name])) {
        continue;
      }
      $emitted_groups[$group_name] = TRUE;
      $children = [];
      foreach (($groups[$group_name]['children'] ?? []) as $child) {
        if (isset($fields[$child])) {
          $children[] = $child;
        }
      }
      $layout[] = [
        'type' => 'group',
        'name' => $group_name,
        'label' => (string) ($groups[$group_name]['label'] ?? ''),
        'children' => $children,
      ];
    }

    return $layout;
  }

  /**
   * Get the titles of the selected cross content nodes.
   *
   * Only the selected nodes are read: the widget searches the other ones
   * through /api/vactory-dashboard/cross-content-search.
   *
   * @param array $nids
   *   The selected node IDs.
   *
   * @return array
   *   Node titles keyed by nid, in the current language when translated,
   *   otherwise in the node original language.
   */
  public function getCrossContentOptions(array $nids) {
    $nids = array_filter(array_map('intval', $nids));
    if (empty($nids)) {
      return [];
    }

    $language = \Drupal::languageManager()->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();
    $rows = \Drupal::database()
      ->select('node_field_data', 'n')
      ->fields('n', ['nid', 'title', 'langcode', 'default_langcode'])
      ->condition('n.nid', $nids, 'IN')
      ->execute();

    $options = [];
    foreach ($rows as $row) {
      // Current language wins, original language is the fallback.
      if ($row->langcode === $language || ($row->default_langcode && !isset($options[$row->nid]))) {
        $options[$row->nid] = $row->title;
      }
    }
    return $options;
  }

  /**
   * Fill the cross content fields options with the selected nodes titles.
   *
   * @param array $fields
   *   The fields keyed by machine name (as returned by getBundleFields()).
   * @param array $node_data
   *   The node data (as returned by processNode()).
   *
   * @return array
   *   The fields with their cross content options filled.
   */
  public function attachCrossContentOptions(array $fields, array $node_data) {
    foreach ($fields as $field_name => $field) {
      if (($field['type'] ?? '') === 'field_cross_content') {
        $fields[$field_name]['options'] = $this->getCrossContentOptions($node_data[$field_name] ?? []);
      }
    }
    return $fields;
  }

  /**
   * Load entity reference options.
   */
  public function load_entity_reference_options(array $field_definition): array {
    $target_type = $field_definition['settings']['target_type'] ?? NULL;
    $handler_settings = $field_definition['settings']['handler_settings'] ?? [];
    $langcode = $field_definition['langcode'] ?? \Drupal::languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_URL)
      ->getId();

    if (!$target_type) {
      return [];
    }

    $entity_storage = \Drupal::entityTypeManager()->getStorage($target_type);

    // Add conditions for bundles if specified
    $query = $entity_storage->getQuery();
    $query->accessCheck(TRUE);

    // Handle target bundles (e.g. specific vocabularies or content types)
    if (!empty($handler_settings['target_bundles'])) {
      $bundle_keys = array_keys($handler_settings['target_bundles']);

      // Get the entity type definition
      $entity_type_definition = $this->entityTypeManager->getDefinition($target_type);
      $bundle_key = $entity_type_definition->getKey('bundle');

      if ($target_type === 'taxonomy_term') {
        // Taxonomy terms use 'vid' as the bundle key
        $query->condition('vid', $bundle_keys, 'IN');
      }
      elseif ($target_type === 'node') {
        // Nodes use 'type' as the bundle key
        $query->condition('type', $bundle_keys, 'IN');
      }
      elseif ($bundle_key) {
        // Other entity types with a bundle key
        $query->condition($bundle_key, $bundle_keys, 'IN');
      }
    }

    $ids = $query->execute();
    $entities = $entity_storage->loadMultiple($ids);

    $options = [];
    foreach ($entities as $entity) {
      if ($entity instanceof TranslatableInterface && $entity->hasTranslation($langcode)) {
        $entity = $entity->getTranslation($langcode);
      }

      if ($entity->label()) {
        $options[$entity->id()] = $entity->label();
      }
    }

    return $options;
  }

  /**
   * Check if bundle has any paragraph field.
   */
  public function hasParagraphsField(array &$fields): bool {
    foreach ($fields as $field_name => $field) {
      if ($field['type'] === 'entity_reference_revisions' &&
        isset($field['settings']['target_type']) &&
        $field['settings']['target_type'] === 'paragraph') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Get referenced taxonomies.
   */
  public function getReferencedTaxonomies($bundle) {
    // Load saved config with selected vocabularies.
    $config = $this->configFactory->get('vactory_dashboard.advanced.content_types');
    $taxonomy_selections = $config->get('taxonomy_selections') ?? [];

    // Get selected vocabularies for this bundle.
    $selected_vocabularies = $taxonomy_selections[$bundle] ?? [];

    $result = [];
    foreach ($selected_vocabularies as $vocab_id) {
      $vocabulary = Vocabulary::load($vocab_id);
      if ($vocabulary) {
        $result[] = [
          'id' => $vocab_id,
          'label' => $vocabulary->label(),
        ];
      }
    }

    return $result;
  }

  /**
   * Update paragraphs in given node.
   */
  public function updateParagraphsInNode(&$node, $blocks, $language, $node_default_lang) {
    $paragraph_field = $this->getParagraphFieldName($node->bundle());
    if (!empty($blocks)) {
      $blocks = $this->restrictBlocksToParagraphs($blocks, $this->getNodeParagraphs($node, $paragraph_field), $language == $node_default_lang);
      $ordered_paragraphs = [];
      foreach ($blocks as $block) {
        $bundle = $block['bundle'] ?? "vactory_component";
        $handlers = [
          'vactory_component' => 'updateParagraphTemplatesInNode',
          'vactory_paragraph_block' => 'updateParagraphBlocksInNode',
          'views_reference' => 'updateParagraphViewsInNode',
          'vactory_paragraph_multi_template' => 'updateParagraphMultipleInNode',
        ];
        if (isset($handlers[$bundle])) {
          $this->{$handlers[$bundle]}($block, $language, $node_default_lang, $ordered_paragraphs);
        }
        else {
          $ordered_paragraphs[] = [
            'target_id' => $block['id'],
            'target_revision_id' => $block['revision_id'],
          ];
        }
      }
      if (!empty($ordered_paragraphs)) {
        $node->set($paragraph_field, $ordered_paragraphs);
      }
    }
    else {
      $node->set($paragraph_field, []);
    }
  }

  /**
   * Returns the paragraphs of a node: top level ones and their nested ones.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $node
   *   The node.
   * @param string|null $field_name
   *   The paragraph field of the node.
   *
   * @return array
   *   Keyed by id of a top level paragraph: "revision", the revision the node
   *   refers to, and "nested", the ids of its nested paragraphs.
   */
  protected function getNodeParagraphs(FieldableEntityInterface $node, ?string $field_name): array {
    $paragraphs = [];
    if ($field_name === NULL || !$node->hasField($field_name)) {
      return $paragraphs;
    }
    foreach ($node->get($field_name) as $item) {
      if ($item->entity instanceof FieldableEntityInterface) {
        $paragraphs[(string) $item->target_id] = [
          'revision' => $item->target_revision_id,
          'nested' => $this->getNestedParagraphIds($item->entity),
        ];
      }
    }
    return $paragraphs;
  }

  /**
   * Returns the ids of the paragraphs nested in a paragraph, at any depth.
   */
  protected function getNestedParagraphIds(FieldableEntityInterface $paragraph): array {
    $ids = [];
    foreach ($paragraph->getFields(FALSE) as $items) {
      $definition = $items->getFieldDefinition();
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph') {
        continue;
      }
      foreach ($items->referencedEntities() as $nested) {
        $ids[] = (string) $nested->id();
        $ids = array_merge($ids, $this->getNestedParagraphIds($nested));
      }
    }
    return $ids;
  }

  /**
   * Keeps the paragraph ids of the blocks that belong to the node.
   *
   * The editor sends the id of each paragraph it updates. A block id must be
   * a top level paragraph of the node, and the id of an item a paragraph
   * nested in that block; else the block, or the item, gives a new paragraph
   * with the content sent. In a translation, where only existing blocks are
   * updated, a block that is not of the node is left out.
   *
   * @param array $blocks
   *   The blocks sent by the editor.
   * @param array $paragraphs
   *   The paragraphs of the node, from ::getNodeParagraphs().
   * @param bool $default_language
   *   Whether the blocks are saved in the default language of the node.
   *
   * @return array
   *   The blocks.
   */
  protected function restrictBlocksToParagraphs(array $blocks, array $paragraphs, bool $default_language): array {
    $kept = [];
    foreach ($blocks as $block) {
      $block = is_array($block) ? $this->restrictBlockToParagraphs($block, $paragraphs, $default_language) : NULL;
      if ($block !== NULL) {
        $kept[] = $block;
      }
    }
    return $kept;
  }

  /**
   * Keeps the paragraph ids of a block that belong to the node.
   *
   * A block of a type without handler only refers to its paragraph: it keeps
   * the revision the node refers to.
   *
   * @see ::restrictBlocksToParagraphs()
   *
   * @return array|null
   *   The block, NULL when it is left out.
   */
  protected function restrictBlockToParagraphs(array $block, array $paragraphs, bool $default_language): ?array {
    $id = $block['id'] ?? NULL;
    $paragraph = is_scalar($id) ? $paragraphs[(string) $id] ?? NULL : NULL;
    $handled = in_array($block['bundle'] ?? 'vactory_component', [
      'vactory_component',
      'vactory_paragraph_block',
      'views_reference',
      'vactory_paragraph_multi_template',
    ], TRUE);
    if (!$handled) {
      return $paragraph ? ['revision_id' => $paragraph['revision']] + $block : NULL;
    }
    if (!empty($block['is_new']) && $default_language) {
      $paragraph = NULL;
    }
    elseif (!$paragraph) {
      if (!$default_language) {
        return NULL;
      }
      $block['is_new'] = TRUE;
      unset($block['id']);
    }
    if (!empty($block['items']) && is_array($block['items'])) {
      $block['items'] = $this->restrictItemsToParagraphs($block['items'], $paragraph['nested'] ?? []);
    }
    return $block;
  }

  /**
   * Removes the ids of the items that are not nested in the block.
   *
   * @param array $items
   *   The items of a block, as sent by the editor.
   * @param string[] $nested
   *   The ids of the paragraphs nested in the block.
   *
   * @return array
   *   The items; an item without id gives a new paragraph.
   */
  protected function restrictItemsToParagraphs(array $items, array $nested): array {
    foreach ($items as $delta => $item) {
      if (isset($item['id']) && !$this->isParagraphOf($item['id'], $nested)) {
        unset($items[$delta]['id']);
      }
    }
    return $items;
  }

  /**
   * Whether an id sent by the editor is one of the given paragraph ids.
   */
  protected function isParagraphOf($id, array $paragraph_ids): bool {
    return is_scalar($id) && in_array((string) $id, $paragraph_ids, TRUE);
  }

  /**
   * Update paragraph templates in node.
   */
  private function updateParagraphTemplatesInNode($block, $language, $node_default_lang, &$ordered_paragraphs) {
    $paragraph = [
      "type" => "vactory_component",
      "field_vactory_title" => $block['title'] ?? NULL,
      "field_vactory_flag" => $block['show_title'] ?? NULL,
      "field_vactory_flag_2" => $block['show_in_anchor_menu'] ?? NULL,
      "field_titre_ancre" => $block['anchor_title'] ?? NULL,
      "container_spacing" => $block['spacing'] ?? NULL,
      "field_vactory_component" => [
        "widget_id" => $block['widget_id'],
        "widget_data" => json_encode($this->prepareWidgetDataForSave($block['widget_data'], $block['widget_id'])),
      ],
      "paragraph_identifier" => $block['paragraph_id'] ?? '',
      "paragraph_container" => $block['width'] ?? NULL,
      "paragraph_css_class" => $block['css_classes'] ?? NULL,
      "field_background_color" => !empty($block['color']) ? ['color' => $block['color']] : NULL,
      "paragraph_background_image" => !empty($block['image']) ? ['target_id' => $block["imageID"]] : NULL,
      "field_position_image_x" => $block['positionImageX'] ?? '',
      "field_position_image_y" => $block['positionImageY'] ?? '',
      "field_size_image" => $block['imageSize'] ?? '',
      "field_paragraph_hide_lg" => !empty($block['hideDesktop']) ? 1 : 0,
      "field_paragraph_hide_sm" => !empty($block['hideMobile']) ? 1 : 0,
      "paragraph_background_parallax" => !empty($block['enableParallax']) ? 1 : 0,
    ];
    $is_new = $block['is_new'] ?? FALSE;
    // Paragraph translate.
    if ($language != $node_default_lang) {
      // Handle translations.
      $paragraph_entity = Paragraph::load($block['id']);
      // Check if translation exists, if not create it first.
      if (!$paragraph_entity->hasTranslation($language)) {
        $paragraph_entity->addTranslation($language, $paragraph_entity->toArray());
      }
      $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language);
    }
    else {
      if ($is_new) {
        $paragraph['langcode'] = $language;
        $paragraph_entity = Paragraph::create($paragraph);
        $paragraph_entity->save();
      }
      else {
        $paragraph_entity = Paragraph::load($block['id']);
        $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language);
      }
    }
    if ($paragraph_entity instanceof ParagraphInterface) {
      $ordered_paragraphs[] = [
        'target_id' => $paragraph_entity->id(),
        'target_revision_id' => \Drupal::entityTypeManager()
          ->getStorage('paragraph')
          ->getLatestRevisionId($paragraph_entity->id()),
      ];
    }
  }

  /**
   * Update paragraph blocks in node.
   */
  private function updateParagraphBlocksInNode($block, $language, $node_default_lang, &$ordered_paragraphs) {
    $existing_block_id = $block['block_settings']['id'] ?? NULL;
    $paragraph = [
      "type" => "vactory_paragraph_block",
      "field_vactory_title" => $block['title'] ?? NULL,
      "field_vactory_flag" => $block['show_title'] ?? NULL,
      "field_vactory_flag_2" => $block['show_in_anchor_menu'] ?? NULL,
      "field_titre_ancre" => $block['anchor_title'] ?? NULL,
      "container_spacing" => $block['spacing'] ?? NULL,
      "field_vactory_block" => [
        "plugin_id" => $block['blockType'],
        "settings" => $block['blockType'] === $existing_block_id ? $block['block_settings'] ?? [] : [],
      ],
      "field_vactory_body" => [
        'value' => $block['content'] ?? '',
        'format' => 'full_html',
      ],
      "paragraph_identifier" => $block['paragraph_id'] ?? '',
      "paragraph_container" => $block['width'] ?? NULL,
      "paragraph_css_class" => $block['css_classes'] ?? NULL,
      "field_background_color" => !empty($block['color']) ? ['color' => $block['color']] : NULL,
      "paragraph_background_image" => !empty($block['image']) ? ['target_id' => $block["imageID"]] : NULL,
      "field_position_image_x" => $block['positionImageX'] ?? '',
      "field_position_image_y" => $block['positionImageY'] ?? '',
      "field_size_image" => $block['imageSize'] ?? '',
      "field_paragraph_hide_lg" => !empty($block['hideDesktop']) ? 1 : 0,
      "field_paragraph_hide_sm" => !empty($block['hideMobile']) ? 1 : 0,
      "paragraph_background_parallax" => !empty($block['enableParallax']) ? 1 : 0,
    ];
    $is_new = $block['is_new'] ?? FALSE;
    // Paragraph translate.
    if ($language != $node_default_lang) {
      // Handle translations.
      $paragraph_entity = Paragraph::load($block['id']);

      // Check if translation exists, if not create it first.
      if (!$paragraph_entity->hasTranslation($language)) {
        $paragraph_entity->addTranslation($language, $paragraph_entity->toArray());
      }

      $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language, 'block');
    }
    else {
      if ($is_new) {
        $paragraph['langcode'] = $language;
        $paragraph_entity = Paragraph::create($paragraph);
        $paragraph_entity->save();
      }
      else {
        $paragraph_entity = Paragraph::load($block['id']);
        $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language, 'block');
      }
    }
    if ($paragraph_entity instanceof ParagraphInterface) {
      $ordered_paragraphs[] = [
        'target_id' => $paragraph_entity->id(),
        'target_revision_id' => \Drupal::entityTypeManager()
          ->getStorage('paragraph')
          ->getLatestRevisionId($paragraph_entity->id()),
      ];
    }
  }

  /**
   * Updates or creates a "views_reference" paragraph entity for a node.
   *
   * This method handles both creation of new paragraphs and updates of existing
   * ones, including multilingual translations when the current language differs
   * from the node's default language.
   *
   * The method also populates a passed-in list of ordered paragraph references
   * (used later to attach to the node).
   *
   * @param array $block
   *   An associative array containing block data.
   * @param string $language
   *   The current language code.
   * @param string $node_default_lang
   *   The default language code of the node.
   * @param array &$ordered_paragraphs
   *   A reference to the array that collects paragraph entity references
   *   (with target_id and target_revision_id) to later attach to the node.
   */
  private function updateParagraphViewsInNode($block, $language, $node_default_lang, &$ordered_paragraphs) {
    $existing_view_id = $block['block_settings']['id'] ?? NULL;
    $paragraph = [
      "type" => "views_reference",
      "field_vactory_title" => $block['title'] ?? NULL,
      "field_vactory_flag_2" => $block['show_in_anchor_menu'] ?? NULL,
      "field_titre_ancre" => $block['anchor_title'] ?? NULL,
      "container_spacing" => $block['spacing'] ?? NULL,
      "field_views_reference" => [
        "target_id" => $block['blockType'],
        "display_id" => $block['displayID'],
        "settings" => $block['blockType'] === $existing_view_id ? $block['block_settings'] ?? [] : [],
      ],

      /* start configuration */
      "paragraph_identifier" => $block['paragraph_id'] ?? '',
      "paragraph_container" => $block['width'] ?? NULL,
      "paragraph_css_class" => $block['css_classes'] ?? NULL,
      "field_background_color" => !empty($block['color']) ? ['color' => $block['color']] : NULL,
      "paragraph_background_image" => !empty($block['image']) ? ['target_id' => $block["imageID"]] : NULL,
      "field_position_image_x" => $block['positionImageX'] ?? '',
      "field_position_image_y" => $block['positionImageY'] ?? '',
      "field_size_image" => $block['imageSize'] ?? '',
      "field_paragraph_hide_lg" => !empty($block['hideDesktop']) ? 1 : 0,
      "field_paragraph_hide_sm" => !empty($block['hideMobile']) ? 1 : 0,
      "paragraph_background_parallax" => !empty($block['enableParallax']) ? 1 : 0,
      /* end configuration */
    ];
    $is_new = $block['is_new'] ?? FALSE;
    // Paragraph translate.
    if ($language != $node_default_lang) {
      // Handle translations.
      $paragraph_entity = Paragraph::load($block['id']);
      // Check if translation exists, if not create it first.
      if (!$paragraph_entity->hasTranslation($language)) {
        $paragraph_entity->addTranslation($language, $paragraph_entity->toArray());
      }
      $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language, 'view');
    }
    else {
      if ($is_new) {
        $paragraph['langcode'] = $language;
        $paragraph_entity = Paragraph::create($paragraph);
        $paragraph_entity->save();
      }
      else {
        $paragraph_entity = Paragraph::load($block['id']);
        $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language, 'view');
      }
    }
    if ($paragraph_entity instanceof ParagraphInterface) {
      $ordered_paragraphs[] = [
        'target_id' => $paragraph_entity->id(),
        'target_revision_id' => \Drupal::entityTypeManager()
          ->getStorage('paragraph')
          ->getLatestRevisionId($paragraph_entity->id()),
      ];
    }
  }

  /**
   * Updates or creates a "vactory_paragraph_multi_template" paragraph entity.
   *
   * This method manages both creation and updating of paragraphs that contain
   * multiple "tab" child paragraphs.
   *
   * @param array $block
   *   An associative array containing block data.
   * @param string $language
   *   The current language code.
   * @param string $node_default_lang
   *   The default language code of the node.
   * @param array &$ordered_paragraphs
   *   A reference to the array collecting ordered paragraph entity references
   *   (with target_id and target_revision_id) to later attach to the node.
   */
  private function updateParagraphMultipleInNode($block, $language, $node_default_lang, &$ordered_paragraphs) {
    $field_vactory_paragraph_tab = [];
    if (!empty($block['items']) && is_array($block['items'])) {
      foreach ($block['items'] as $item) {
        // If paragraph exists → update it
        if (!empty($item['id'])) {
          $paragraph_entity = $this->entityTypeManager
            ->getStorage('paragraph')
            ->load($item['id']);

          if ($paragraph_entity) {
            // Update fields if provided
            if (isset($item['title'])) {
              $paragraph_entity->set('field_vactory_title', $item['title']);
            }

            // Update tab_id if provided
            if (isset($item['tab_id'])) {
              $paragraph_entity->set('paragraph_identifier', $item['tab_id']);
            }

            // Save widgets if provided
            if (!empty($item['widgets']) && is_array($item['widgets'])) {
              $components = [];
              foreach ($item['widgets'] as $widget) {
                $components[] = [
                  'widget_id' => $widget['widget_id'] ?? '',
                  'widget_data' => json_encode($widget['widget_data'] ?? []),
                ];
              }
              $paragraph_entity->set('field_tab_templates', $components);
            }

            // Mark as new revision
            $paragraph_entity->setNewRevision(TRUE);
            $paragraph_entity->save();

            $field_vactory_paragraph_tab[] = [
              'target_id' => $paragraph_entity->id(),
              'target_revision_id' => $paragraph_entity->getRevisionId(),
            ];
          }
        }
        // If paragraph doesn't exist → create it
        else {
          $tab_paragraph = Paragraph::create([
            'type' => 'vactory_paragraph_tab',
            'field_vactory_title' => $item['title'] ?? '',
            'paragraph_identifier' => $item['tab_id'] ?? '',
          ]);

          // Save widgets if provided
          if (!empty($item['widgets']) && is_array($item['widgets'])) {
            $components = [];
            foreach ($item['widgets'] as $widget) {
              $components[] = [
                'widget_id' => $widget['widget_id'] ?? '',
                'widget_data' => json_encode($widget['widget_data'] ?? []),
              ];
            }
            $tab_paragraph->set('field_tab_templates', $components);
          }

          $tab_paragraph->save();

          $field_vactory_paragraph_tab[] = [
            'target_id' => $tab_paragraph->id(),
            'target_revision_id' => $tab_paragraph->getRevisionId(),
          ];
        }
      }
    }

    $paragraph = [
      "type" => "vactory_paragraph_multi_template",
      "field_vactory_title" => $block['title'] ?? NULL,
      "field_vactory_flag" => $block['show_title'] ?? NULL,
      "field_vactory_flag_2" => $block['show_in_anchor_menu'] ?? NULL,
      "field_titre_ancre" => $block['anchor_title'] ?? NULL,
      "container_spacing" => $block['spacing'] ?? NULL,
      "field_multi_paragraph_type" => $block['display'] ?? NULL,
      "field_paragraph_introduction" => $block['introduction'] ?? NULL,
      "field_vactory_paragraph_tab" => $field_vactory_paragraph_tab,
      "paragraph_identifier" => $block['paragraph_id'] ?? '',
      "paragraph_container" => $block['width'] ?? NULL,
      "paragraph_css_class" => $block['css_classes'] ?? NULL,
      "field_background_color" => !empty($block['color']) ? ['color' => $block['color']] : NULL,
      "paragraph_background_image" => !empty($block['image']) ? ['target_id' => $block["imageID"]] : NULL,
      "field_position_image_x" => $block['positionImageX'] ?? '',
      "field_position_image_y" => $block['positionImageY'] ?? '',
      "field_size_image" => $block['imageSize'] ?? '',
      "field_paragraph_hide_lg" => !empty($block['hideDesktop']) ? 1 : 0,
      "field_paragraph_hide_sm" => !empty($block['hideMobile']) ? 1 : 0,
      "paragraph_background_parallax" => !empty($block['enableParallax']) ? 1 : 0,
    ];

    $is_new = $block['is_new'] ?? FALSE;
    // Paragraph translate.
    if ($language != $node_default_lang) {
      // Handle translations.
      $paragraph_entity = Paragraph::load($block['id']);
      // Check if translation exists, if not create it first.
      if (!$paragraph_entity->hasTranslation($language)) {
        $paragraph_entity->addTranslation($language, $paragraph_entity->toArray());
      }
      $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language, 'multiple', [
        'field_vactory_paragraph_tab' => $field_vactory_paragraph_tab,
      ]);
    }
    else {
      if ($is_new) {
        $paragraph['langcode'] = $language;
        $paragraph_entity = Paragraph::create($paragraph);
        $paragraph_entity->save();
      }
      else {
        $paragraph_entity = Paragraph::load($block['id']);
        $this->updateParagraphAppearanceSettings($paragraph_entity, $block, $language, 'multiple', [
          'field_vactory_paragraph_tab' => $field_vactory_paragraph_tab,
        ]);
      }
    }
    if ($paragraph_entity instanceof ParagraphInterface) {
      $ordered_paragraphs[] = [
        'target_id' => $paragraph_entity->id(),
        'target_revision_id' => \Drupal::entityTypeManager()
          ->getStorage('paragraph')
          ->getLatestRevisionId($paragraph_entity->id()),
      ];
    }
  }

  /**
   * Saves paragraph blocks into a node's "field_vactory_paragraphs" field.
   *
   * This method takes an array of structured "blocks", builds corresponding
   * Paragraph entities based on their bundle type, and attaches them to the
   * given node. Each block can represent a different type of paragraph,
   * such as:
   * - vactory_component
   * - vactory_paragraph_block
   * - views_reference
   *
   * @param \Drupal\node\Entity\Node $node
   *   The node entity where the paragraphs will be saved (passed by reference).
   * @param array $blocks
   *   An array of associative arrays, each representing a paragraph block.
   * @param string $language
   *   The language code to assign to each created paragraph entity.
   */
  public function saveParagraphsInNode(&$node, $blocks, $language) {
    $paragraph_field = $this->getParagraphFieldName($node->bundle());
    $ordered_paragraphs = [];
    if (!empty($blocks)) {
      // A new node has no paragraph yet: every paragraph is created.
      $blocks = $this->restrictBlocksToParagraphs($blocks, [], TRUE);
      foreach ($blocks as $block) {
        $bundle = $block['bundle'] ?? "vactory_component";
        $paragraph = [
          "type" => $bundle,
          "field_vactory_title" => $block['title'] ?? NULL,
          "field_vactory_flag" => $block['show_title'] ?? NULL,
          "field_vactory_flag_2" => $block['show_in_anchor_menu'] ?? NULL,
          "field_titre_ancre" => $block['anchor_title'] ?? NULL,
          "container_spacing" => $block['spacing'] ?? NULL,

          /* start configuration */
          "paragraph_identifier" => $block['paragraph_id'] ?? '',
          "paragraph_container" => $block['width'] ?? NULL,
          "paragraph_css_class" => $block['css_classes'] ?? NULL,
          "field_background_color" => !empty($block['color']) ? ['color' => $block['color']] : NULL,
          "paragraph_background_image" => !empty($block['image']) ? ['target_id' => $block["imageID"]] : NULL,
          "field_position_image_x" => $block['positionImageX'] ?? '',
          "field_position_image_y" => $block['positionImageY'] ?? '',
          "field_size_image" => $block['imageSize'] ?? '',
          "field_paragraph_hide_lg" => !empty($block['hideDesktop']) ? 1 : 0,
          "field_paragraph_hide_sm" => !empty($block['hideMobile']) ? 1 : 0,
          "paragraph_background_parallax" => !empty($block['enableParallax']) ? 1 : 0,
          /* end configuration */
        ];
        if ($bundle === 'vactory_component') {
          $paragraph['field_vactory_component'] = [
            "widget_id" => $block['widget_id'],
            "widget_data" => json_encode($this->prepareWidgetDataForSave($block['widget_data'], $block['widget_id'])),
          ];
        }
        else {
          if ($bundle === 'vactory_paragraph_block') {
            $paragraph['field_vactory_block'] = [
              "plugin_id" => $block['blockType'],
              "settings" => [],
            ];
            $paragraph['field_vactory_body'] = [
              'value' => $block['content'] ?? '',
              'format' => 'full_html',
            ];
          }
          else {
            if ($bundle === 'views_reference') {
              $paragraph['field_views_reference'] = [
                "target_id" => $block['blockType'],
                "display_id" => $block['displayID'],
              ];
            }
            else {
              if ($bundle === 'vactory_paragraph_multi_template') {
                $field_vactory_paragraph_tab = [];

                if (!empty($block['items']) && is_array($block['items'])) {
                  foreach ($block['items'] as $item) {
                    // If paragraph exists → update it
                    if (!empty($item['id'])) {
                      $paragraph_entity = $this->entityTypeManager
                        ->getStorage('paragraph')
                        ->load($item['id']);

                      if ($paragraph_entity) {
                        // Update fields if provided
                        if (isset($item['title'])) {
                          $paragraph_entity->set('field_vactory_title', $item['title']);
                        }

                        // Update tab_id if provided
                        if (isset($item['tab_id'])) {
                          $paragraph_entity->set('paragraph_identifier', $item['tab_id']);
                        }

                        // Save widgets if provided
                        if (!empty($item['widgets']) && is_array($item['widgets'])) {
                          $components = [];
                          foreach ($item['widgets'] as $widget) {
                            $components[] = [
                              'widget_id' => $widget['widget_id'] ?? '',
                              'widget_data' => json_encode($widget['widget_data'] ?? []),
                            ];
                          }
                          $paragraph_entity->set('field_tab_templates', $components);
                        }

                        // Mark as new revision
                        $paragraph_entity->setNewRevision(TRUE);
                        $paragraph_entity->save();

                        $field_vactory_paragraph_tab[] = [
                          'target_id' => $paragraph_entity->id(),
                          'target_revision_id' => $paragraph_entity->getRevisionId(),
                        ];
                      }
                    }
                    // If paragraph doesn't exist → create it
                    else {
                      $tab_paragraph = Paragraph::create([
                        'type' => 'vactory_paragraph_tab',
                        'field_vactory_title' => $item['title'] ?? '',
                        'paragraph_identifier' => $item['tab_id'] ?? '',
                      ]);

                      // Save widgets if provided
                      if (!empty($item['widgets']) && is_array($item['widgets'])) {
                        $components = [];
                        foreach ($item['widgets'] as $widget) {
                          $components[] = [
                            'widget_id' => $widget['widget_id'] ?? '',
                            'widget_data' => json_encode($widget['widget_data'] ?? []),
                          ];
                        }
                        $tab_paragraph->set('field_tab_templates', $components);
                      }

                      $tab_paragraph->save();

                      $field_vactory_paragraph_tab[] = [
                        'target_id' => $tab_paragraph->id(),
                        'target_revision_id' => $tab_paragraph->getRevisionId(),
                      ];
                    }
                  }
                }

                $paragraph['field_multi_paragraph_type'] = $block['display'];
                $paragraph['field_paragraph_introduction'] = $block['introduction'];
                $paragraph['field_vactory_paragraph_tab'] = $field_vactory_paragraph_tab;
              }
            }
          }
        }
        $paragraph['langcode'] = $language;
        $paragraph_entity = Paragraph::create($paragraph);
        $paragraph_entity->save();
        $ordered_paragraphs[] = [
          'target_id' => $paragraph_entity->id(),
          'target_revision_id' => \Drupal::entityTypeManager()
            ->getStorage('paragraph')
            ->getLatestRevisionId($paragraph_entity->id()),
        ];
      }
    }
    if (!empty($ordered_paragraphs)) {
      $node->set($paragraph_field, $ordered_paragraphs);
    }
  }

  /**
   * Get paragraph blocks list.
   */
  public function getParagraphBlocksList() {
    $field_vactory_block = $this->entityFieldManager->getFieldDefinitions('paragraph', 'vactory_paragraph_block');
    $field_vactory_block = $field_vactory_block['field_vactory_block'] ?? [];
    $paragraph_blocks = [];

    $blocks = $field_vactory_block->getSettings()['selection_settings']['plugin_ids'] ?? [];

    if (empty($blocks)) {
      // Load all blocks.
      $plugin_definitions = \Drupal::service('block_field.manager')
        ->getBlockDefinitions();
      $custom_block_plugins = [];

      foreach ($plugin_definitions as $plugin_id => $definition) {
        $custom_block_plugins[] = [
          'id' => $plugin_id,
          'label' => $definition['admin_label'] . ' (' . $plugin_id . ')',
        ];
      }
      return $custom_block_plugins;
    }

    foreach ($blocks as $block) {
      $paragraph_blocks[] = [
        'id' => $block,
        'label' => $block,
      ];
    }
    return $paragraph_blocks;
  }

  /**
   * Returns selectable block plugin options for block_field widgets.
   */
  public function getBlockFieldOptions(array $field_settings = [], FieldDefinitionInterface $field_definition = NULL, array $exclude_plugin_ids = [], $grouped = FALSE) {
    $options = [];
    $groups = [];
    if (!\Drupal::moduleHandler()->moduleExists('block_field')) {
      return $grouped ? $groups : $options;
    }

    if ($field_definition) {
      $widget_options = \Drupal::service('plugin.manager.block_field_selection')
        ->getWidgetOptions($field_definition);
      foreach ($widget_options as $category => $category_options) {
        $category = (string) $category;
        foreach ($category_options as $plugin_id => $label) {
          if (isset($exclude_plugin_ids[$plugin_id])) {
            continue;
          }
          $options[$plugin_id] = $label;
          $groups[$category][$plugin_id] = $label;
        }
      }
      return $grouped ? $groups : $options;
    }

    $definitions = \Drupal::service('block_field.manager')->getBlockDefinitions();
    $allowed = $field_settings['selection_settings']['plugin_ids'] ?? [];
    if (!empty($allowed)) {
      $allowed = array_filter($allowed);
    }

    foreach ($definitions as $plugin_id => $definition) {
      if (isset($exclude_plugin_ids[$plugin_id])) {
        continue;
      }
      if (!empty($allowed) && !isset($allowed[$plugin_id])) {
        continue;
      }
      $label = $definition['admin_label'] ?? $plugin_id;
      $category = (string) ($definition['category'] ?? 'Other');
      $options[$plugin_id] = $label;
      $groups[$category][$plugin_id] = $label;
    }

    return $grouped ? $groups : $options;
  }

  /**
   * Builds a normalized block_field value with plugin configuration.
   */
  public function normalizeBlockFieldItem($plugin_id, array $settings = [], $include_label = FALSE) {
    $item = [
      'plugin_id' => $plugin_id,
      'settings' => $settings,
    ];

    if (empty($plugin_id)) {
      return $item;
    }

    $block_manager = \Drupal::service('plugin.manager.block');
    if (!$block_manager->hasDefinition($plugin_id)) {
      return $item;
    }

    $instance = $block_manager->createInstance($plugin_id, $settings);
    $configuration = $instance->getConfiguration();
    if (isset($configuration['label_display']) && $configuration['label_display'] === 0) {
      $configuration['label_display'] = FALSE;
    }
    $item['settings'] = $configuration;

    if ($include_label) {
      $item['label'] = $instance->label() ?: ($configuration['label'] ?? $plugin_id);
    }

    return $item;
  }

  /**
   * Converts submitted block_field values for entity storage.
   */
  public function buildBlockFieldValues(array $items) {
    $values = [];
    foreach ($items as $item) {
      if (empty($item['plugin_id'])) {
        continue;
      }
      $normalized = $this->normalizeBlockFieldItem(
        $item['plugin_id'],
        is_array($item['settings'] ?? NULL) ? $item['settings'] : []
      );
      $values[] = [
        'plugin_id' => $normalized['plugin_id'],
        'settings' => $normalized['settings'],
      ];
    }
    return $values;
  }

  /**
   * Get paragraph views list.
   */

  public function getParagraphViewsList() {
    $view_storage = \Drupal::entityTypeManager()->getStorage('view');
    $all_views = $view_storage->loadMultiple();

    $paragraph_views = [];

    foreach ($all_views as $view_id => $view_config) {
      if (!$view_config->status()) {
        continue; // Skip disabled views
      }

      $paragraph_views[] = [
        'id' => $view_id,
        'label' => $view_config->label(),
      ];
    }

    return $paragraph_views;
  }

  /**
   * Get all displays of a given view.
   *
   * @param string $view_id
   *   The ID of the view.
   *
   * @return array
   *   An array of display IDs and their titles.
   */
  public function getViewDisplays($view_id) {
    $view = Views::getView($view_id);

    if (!$view) {
      return [];
    }

    $displays = [];

    foreach ($view->storage->get('display') as $display_id => $display) {
      if ($display['display_plugin'] === 'page') {
        $displays[$display_id] = $display['display_title'] ?? $display_id;
      }
    }

    return $displays;
  }

  /**
   * Retrieves the enabled status of specific Paragraph types
   * for a given content type's "field_vactory_paragraphs" field.
   *
   * This method checks if the following Paragraph bundles are enabled:
   * - views_reference
   * - vactory_paragraph_block
   * - vactory_component
   * - vactory_paragraph_multi_template
   *
   * @param string $paragraph_bundle
   *   (Unused) The machine name of a Paragraph type (kept for potential future
   *   use).
   * @param string $bundle
   *   (Optional) The machine name of the content type (node bundle).
   *   Defaults to 'vactory_page'.
   *
   * @return array
   *   An associative array indicating whether each of the target paragraph
   *   types is enabled, or FALSE if the field or configuration is not found.
   */
  public function isParagraphTypeEnabled($bundle = "vactory_page"): array {
    $paragraph_field = $this->getParagraphFieldName($bundle);
    $field_config = FieldConfig::loadByName('node', $bundle, $paragraph_field);
    if (!$field_config) {
      return [];
    }

    $settings = $field_config->getSettings();
    $target_bundles = $settings['handler_settings']['target_bundles'] ?? NULL;

    $paragraph_types = [
      '#isParagraphViewEnabled' => 'views_reference',
      '#isParagraphBlockEnabled' => 'vactory_paragraph_block',
      '#isParagraphTemplateEnabled' => 'vactory_component',
      '#isParagraphMultipleEnabled' => 'vactory_paragraph_multi_template',
    ];

    $types = [];

    foreach ($paragraph_types as $key => $bundle_name) {
      if ($target_bundles !== NULL) {
        // Check if bundle exists in target_bundles.
        $types[$key] = array_key_exists($bundle_name, $target_bundles);
      }
      else {
        // Check if paragraph type exists.
        $paragraph_type = ParagraphsType::load($bundle_name);
        if ($paragraph_type instanceof ParagraphsTypeInterface) {
          $types[$key] = TRUE;
        }
      }
    }

    return $types;
  }

  /**
   * Update paragraph template appearance settings.
   *
   * @todo: move to paragraph service.
   */
  private function updateParagraphAppearanceSettings($paragraph_entity, $block, $language, $paragraph_type = 'template', $extra_data = []) {
    switch ($paragraph_type) {
      case 'template':
        $paragraph_entity->getTranslation($language)
          ->set('field_vactory_component', [
            "widget_id" => $block['widget_id'],
            "widget_data" => json_encode($this->prepareWidgetDataForSave($block['widget_data'], $block['widget_id'])),
          ]);
        break;
      case 'block':
        $existing_block_id = $block['block_settings']['id'] ?? NULL;
        $paragraph_entity->getTranslation($language)
          ->set('field_vactory_block', [
            "plugin_id" => $block['blockType'],
            "settings" => $block['blockType'] === $existing_block_id ? $block['block_settings'] ?? [] : [],
          ]);
        if ($paragraph_entity->hasField('field_vactory_body')) {
          $paragraph_entity->getTranslation($language)
            ->set('field_vactory_body', [
              'value' => $block['content'] ?? '',
              'format' => 'full_html',
            ]);
        }
        break;
      case 'view':
        $existing_view_id = $block['block_settings']['id'] ?? NULL;
        $paragraph_entity->getTranslation($language)
          ->set('field_views_reference', [
            "target_id" => $block['blockType'],
            "display_id" => $block['displayID'],
            "settings" => $block['blockType'] === $existing_view_id ? $block['block_settings'] ?? [] : [],
          ]);
        break;
      case 'multiple':
        $paragraph_entity->getTranslation($language)
          ->set('field_vactory_paragraph_tab', $extra_data['field_vactory_paragraph_tab']);
        if ($paragraph_entity->hasField('field_paragraph_introduction') && isset($block['introduction'])) {
          $paragraph_entity->getTranslation($language)
            ->set('field_paragraph_introduction', $block['introduction']);
        }
        if ($paragraph_entity->hasField('field_multi_paragraph_type') && isset($block['display'])) {
          $paragraph_entity->getTranslation($language)
            ->set('field_multi_paragraph_type', $block['display']);
        }
        break;
    }

    if ($paragraph_entity->hasField('field_vactory_title') && isset($block['title'])) {
      $paragraph_entity->getTranslation($language)
        ->set('field_vactory_title', $block['title']);
    }

    if ($paragraph_entity->hasField('field_vactory_flag')) {
      $paragraph_entity->getTranslation($language)
        ->set('field_vactory_flag', $block['show_title']);
    }

    if ($paragraph_entity->hasField('paragraph_container') && isset($block['width'])) {
      $paragraph_entity->getTranslation($language)
        ->set('paragraph_container', $block['width']);
    }

    if ($paragraph_entity->hasField('container_spacing') && isset($block['spacing'])) {
      $paragraph_entity->getTranslation($language)
        ->set('container_spacing', $block['spacing']);
    }

    if ($paragraph_entity->hasField('field_titre_ancre') && isset($block['anchor_title'])) {
      $paragraph_entity->getTranslation($language)
        ->set('field_titre_ancre', $block['anchor_title']);
    }

    if ($paragraph_entity->hasField('field_vactory_flag_2')) {
      $paragraph_entity->getTranslation($language)
        ->set('field_vactory_flag_2', $block['show_in_anchor_menu']);
    }

    if ($paragraph_entity->hasField('css_classes') && isset($block['css_classes'])) {
      $paragraph_entity->getTranslation($language)
        ->set('paragraph_css_class', $block['css_classes']);
    }

    if ($paragraph_entity->hasField('paragraph_identifier') && isset($block['paragraph_id'])) {
      $paragraph_entity->getTranslation($language)
        ->set('paragraph_identifier', $block['paragraph_id']);
    }
    foreach (DashboardConstants::PARAGARAPH_APPARENCE_FIELDS as $block_key => $field_name) {
      if (!$paragraph_entity->hasField($field_name)) {
        continue;
      }
      if (!isset($block[$block_key])) {
        continue;
      }
      if ($block_key === 'color') {
        $paragraph_entity->getTranslation($language)
          ->set($field_name, ['color' => $block[$block_key]]);
        continue;
      }
      if ($block_key === 'image') {
        $image_id = $block["imageID"] ?? NULL;
        if (isset($image_id) && $image_id !== -1) {
          $paragraph_entity->getTranslation($language)
            ->set($field_name, ['target_id' => $image_id]);
        }
        else {
          $paragraph_entity->getTranslation($language)
            ->set($field_name, []);
        }
        continue;
      }
      $paragraph_entity->getTranslation($language)
        ->set($field_name, $block[$block_key]);
    }
    $paragraph_entity->save();
  }

  /**
   * Returns the scheduler publish/unpublish enabled state for a bundle.
   *
   * @param string $bundle
   *   The node type machine name.
   *
   * @return array
   *   Keys: 'publish_enable', 'unpublish_enable', 'enabled' (either is TRUE).
   */
  public function getSchedulerBundleSettings(string $bundle): array {
    $publish = FALSE;
    $unpublish = FALSE;
    if ($this->moduleHandler->moduleExists('scheduler')) {
      $node_type = $this->entityTypeManager->getStorage('node_type')->load($bundle);
      if ($node_type) {
        $publish = (bool) $node_type->getThirdPartySetting('scheduler', 'publish_enable', FALSE);
        $unpublish = (bool) $node_type->getThirdPartySetting('scheduler', 'unpublish_enable', FALSE);
      }
    }
    return [
      'publish_enable' => $publish,
      'unpublish_enable' => $unpublish,
      'enabled' => $publish || $unpublish,
    ];
  }

  /**
   * Builds render variables for Scheduler and SCMI dashboard controls.
   *
   * @param string $bundle
   *   The node type machine name.
   * @param \Drupal\node\NodeInterface|null $node
   *   Existing node context. Omit on add forms.
   * @param string|null $language
   *   Langcode used to build add-form moderation options.
   *
   * @return array
   *   Scheduler render variables keyed for Drupal render arrays.
   */
  public function getSchedulerRenderSettings(string $bundle, ?NodeInterface $node = NULL, ?string $language = NULL): array {
    $bundle_settings = $this->getSchedulerBundleSettings($bundle);
    $moderation_settings = $node
      ? $this->getSchedulerModerationSettings($node)
      : $this->getSchedulerModerationSettingsForBundle($bundle, $language);

    return [
      '#scheduler_enabled' => $bundle_settings['enabled'],
      '#scheduler_publish_enabled' => $bundle_settings['publish_enable'],
      '#scheduler_unpublish_enabled' => $bundle_settings['unpublish_enable'],
      ...$moderation_settings,
    ];
  }

  /**
   * Returns scheduler moderation options for a new node of the given bundle.
   *
   * @param string $bundle
   *   The node type machine name.
   * @param string|null $language
   *   The langcode to use on the temporary node.
   *
   * @return array
   *   Scheduler Content Moderation Integration options keyed by field name.
   */
  public function getSchedulerModerationSettingsForBundle(string $bundle, ?string $language = NULL): array {
    $node = Node::create([
      'type' => $bundle,
      'langcode' => $language ?: \Drupal::languageManager()->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId(),
    ]);

    return $this->getSchedulerModerationSettings($node);
  }

  /**
   * Returns scheduler moderation options for an existing node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return array
   *   Render variables for SCMI state selects.
   */
  public function getSchedulerModerationSettings(NodeInterface $node): array {
    $enabled = $this->moduleHandler->moduleExists('scheduler_content_moderation_integration')
      && ($node->hasField(self::SCHEDULER_PUBLISH_STATE) || $node->hasField(self::SCHEDULER_UNPUBLISH_STATE));
    return [
      '#scheduler_moderation_enabled' => $enabled,
      '#scheduler_publish_state_options' => $enabled ? $this->getSchedulerModerationOptions($node, self::SCHEDULER_PUBLISH_STATE) : [],
      '#scheduler_unpublish_state_options' => $enabled ? $this->getSchedulerModerationOptions($node, self::SCHEDULER_UNPUBLISH_STATE) : [],
    ];
  }

  /**
   * Saves SCMI publish/unpublish transition states.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node or translation being saved.
   * @param array $scheduler
   *   Scheduler payload from the dashboard.
   */
  public function saveSchedulerModerationFields(NodeInterface $node, array $scheduler): void {
    foreach (self::SCHEDULER_MODERATION_FIELDS as $field_name) {
      if (!$node->hasField($field_name) || !array_key_exists($field_name, $scheduler)) {
        continue;
      }
      $node->set($field_name, $scheduler[$field_name] !== '' ? $scheduler[$field_name] : NULL);
    }
  }

  /**
   * Adds SCMI state values to dashboard node data.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   * @param array $node_data
   *   Node data returned to Alpine.
   */
  private function prepareSchedulerModerationData(NodeInterface $node, array &$node_data): void {
    foreach (self::SCHEDULER_MODERATION_FIELDS as $field_name) {
      if ($node->hasField($field_name)) {
        $node_data[$field_name] = $node->get($field_name)->value ?? '';
      }
    }
  }

  /**
   * Builds available SCMI options for one transition field.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   * @param string $field_name
   *   The SCMI field name.
   *
   * @return array
   *   Options suitable for a dashboard select.
   */
  private function getSchedulerModerationOptions(NodeInterface $node, string $field_name): array {
    if (!$node->hasField($field_name) || !function_exists('\options_allowed_values')) {
      return [];
    }

    $definition = $node->get($field_name)->getFieldDefinition()->getFieldStorageDefinition();
    $options_callback = '\options_allowed_values';
    $options = $options_callback($definition, $node);
    unset($options['_none']);

    if (empty($options)) {
      $options = $this->getWorkflowStateOptions($node, $field_name);
    }

    return array_map('strval', $options);
  }

  /**
   * Returns the moderation information service, if content_moderation is on.
   *
   * The module does not depend on content_moderation: without it, no node is
   * moderated.
   *
   * @return \Drupal\content_moderation\ModerationInformationInterface|null
   *   The service, or NULL when content_moderation is not enabled.
   */
  private function getModerationInformation() {
    if (!\Drupal::hasService('content_moderation.moderation_information')) {
      return NULL;
    }
    return \Drupal::service('content_moderation.moderation_information');
  }

  /**
   * Builds a conservative workflow-state fallback for dashboard SCMI selects.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   * @param string $field_name
   *   The SCMI field name.
   *
   * @return array
   *   Workflow states filtered by publish/unpublish behavior.
   */
  private function getWorkflowStateOptions(NodeInterface $node, string $field_name): array {
    $moderation_information = $this->getModerationInformation();
    if (!$moderation_information || !$moderation_information->isModeratedEntity($node)) {
      return [];
    }

    $workflow = $moderation_information->getWorkflowForEntity($node);
    if (!$workflow) {
      return [];
    }

    $options = [];
    foreach ($workflow->getTypePlugin()->getStates() as $state_id => $state) {
      if (!$state->isDefaultRevisionState()) {
        continue;
      }
      if ($field_name === self::SCHEDULER_PUBLISH_STATE && !$state->isPublishedState()) {
        continue;
      }
      if ($field_name === self::SCHEDULER_UNPUBLISH_STATE && $state->isPublishedState()) {
        continue;
      }
      $options[$state_id] = $state->label();
    }

    return $options;
  }

  /**
   * Build content moderation data for the dashboard state selector.
   *
   * Mirrors Drupal core's ModerationStateWidget: returns the node's current
   * moderation state plus the target states of the transitions the current
   * user is allowed to perform. For non-moderated bundles, 'enabled' is FALSE
   * and the dashboard keeps its legacy published checkbox.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity (may be unsaved/new for the add flow).
   *
   * @return array
   *   Associative array with keys:
   *   - enabled (bool): whether the entity is moderated.
   *   - current_state (string): current moderation state id.
   *   - current_label (string): current moderation state label.
   *   - states (array): list of ['id' => string, 'label' => string], ordered
   *     by workflow state weight, containing the current state plus permitted
   *     transition targets.
   */
  public function getModerationData(NodeInterface $node): array {
    $data = [
      'enabled' => FALSE,
      'current_state' => '',
      'current_label' => '',
      'states' => [],
    ];

    $moderation_information = $this->getModerationInformation();
    if (!$moderation_information || !$moderation_information->isModeratedEntity($node)) {
      return $data;
    }

    $workflow = $moderation_information->getWorkflowForEntity($node);
    if (!$workflow) {
      return $data;
    }

    $type_plugin = $workflow->getTypePlugin();

    // Resolve the current state: explicit field value, the stored original
    // state for an existing node, or the workflow's initial state for a new one.
    $current_state_id = NULL;
    if ($node->hasField('moderation_state') && !$node->get('moderation_state')->isEmpty()) {
      $current_state_id = $node->get('moderation_state')->value;
    }
    if (!$current_state_id && !$node->isNew()) {
      $original_state = $moderation_information->getOriginalState($node);
      if ($original_state) {
        $current_state_id = $original_state->id();
      }
    }
    if (!$current_state_id) {
      $current_state_id = $type_plugin->getInitialState($node)->id();
    }

    $data['enabled'] = TRUE;
    $data['current_state'] = $current_state_id;
    if ($type_plugin->hasState($current_state_id)) {
      $data['current_label'] = (string) $type_plugin->getState($current_state_id)->label();
    }

    // Collect the current state plus permitted transition targets (de-duped).
    $validator = \Drupal::service('content_moderation.state_transition_validation');
    $current_user = \Drupal::currentUser();
    $allowed = [];
    if ($type_plugin->hasState($current_state_id)) {
      $allowed[$current_state_id] = TRUE;
    }
    foreach ($validator->getValidTransitions($node, $current_user) as $transition) {
      $allowed[$transition->to()->id()] = TRUE;
    }

    // Emit in workflow weight order (getStates() is already weight-ordered).
    foreach ($type_plugin->getStates() as $state_id => $state) {
      if (isset($allowed[$state_id])) {
        $data['states'][] = [
          'id' => $state_id,
          'label' => (string) $state->label(),
        ];
      }
    }

    return $data;
  }

  /**
   * Lightweight current moderation state info for list displays.
   *
   * Unlike getModerationData(), this does not compute valid transitions, so it
   * is cheap to call per row in a content listing.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   *
   * @return array
   *   Associative array with keys:
   *   - enabled (bool): whether the entity is moderated.
   *   - state (string): current moderation state id.
   *   - label (string): current moderation state label.
   *   - published (bool): whether that state is a published state.
   */
  public function getModerationStateInfo(NodeInterface $node): array {
    $info = [
      'enabled' => FALSE,
      'state' => '',
      'label' => '',
      'published' => (bool) $node->isPublished(),
    ];

    $moderation_information = $this->getModerationInformation();
    if (!$moderation_information || !$moderation_information->isModeratedEntity($node)) {
      return $info;
    }

    $workflow = $moderation_information->getWorkflowForEntity($node);
    if (!$workflow) {
      return $info;
    }

    $type_plugin = $workflow->getTypePlugin();
    $state_id = !$node->get('moderation_state')->isEmpty()
      ? $node->get('moderation_state')->value
      : '';

    $info['enabled'] = TRUE;
    $info['state'] = $state_id;
    if ($state_id && $type_plugin->hasState($state_id)) {
      $state = $type_plugin->getState($state_id);
      $info['label'] = (string) $state->label();
      $info['published'] = $state->isPublishedState();
    }

    return $info;
  }

  /**
   * Save banner in given node.
   */
  public function saveBannerInNode(NodeInterface $node, $banner = []) {
    if ($node->hasField('node_banner_image')) {
      $image_id = $banner['node_banner_image']['id'] ?? NULL;
      if ($image_id !== NULL) {
        $node->set('node_banner_image', $image_id);
      }
    }
    if ($node->hasField('node_banner_mobile_image')) {
      $mobile_image_id = $banner['node_banner_mobile_image']['id'] ?? NULL;
      if ($mobile_image_id !== NULL) {
        $node->set('node_banner_mobile_image', $mobile_image_id);
      }
    }
    if ($node->hasField('node_banner_title')) {
      $node->set('node_banner_title', $banner['node_banner_title'] ?? '');
    }
    if ($node->hasField('node_banner_description')) {
      $node->set('node_banner_description', $banner['node_banner_description'] ?? '');
    }
    if ($node->hasField('node_banner_showbreadcrumb')) {
      $node->set('node_banner_showbreadcrumb', $banner['node_banner_showbreadcrumb'] ?? FALSE);
    }
  }
  /**
   * Save XML Sitemap settings for a node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node entity.
   * @param array $values
   *   The XML Sitemap values (status, priority, changefreq).
   */
  public function saveXmlSitemap(NodeInterface $node, array $values) {
    if (!$this->moduleHandler->moduleExists('xmlsitemap')) {
      return;
    }

    /** @var \Drupal\xmlsitemap\XmlSitemapLinkStorageInterface $link_storage */
    $link_storage = \Drupal::service('xmlsitemap.link_storage');
    $link = $link_storage->load('node', $node->id());

    if (!$link) {
      $link = $link_storage->create($node);
    }

    // Handle status.
    if (isset($values['status'])) {
      if ($values['status'] === 'default') {
        $link['status'] = $link['status_default'] ?? NULL;
        $link['status_override'] = 0;
      }
      else {
        $link['status'] = (int) $values['status'];
        $link['status_override'] = 1;
      }
    }

    // Handle priority.
    if (isset($values['priority'])) {
      if ($values['priority'] === 'default') {
        $link['priority'] = $link['priority_default'] ?? NULL;
        $link['priority_override'] = 0;
      }
      else {
        $link['priority'] = (float) $values['priority'];
        $link['priority_override'] = 1;
      }
    }

    // Handle changefreq.
    if (isset($values['changefreq'])) {
      $link['changefreq'] = (int) $values['changefreq'];
    }

    $link_storage->save($link);
  }

}
