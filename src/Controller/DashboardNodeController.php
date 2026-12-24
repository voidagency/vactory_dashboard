<?php

namespace Drupal\vactory_dashboard\Controller;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Controller\ControllerBase;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Url;
use Drupal\entityqueue\Entity\EntityQueue;
use Drupal\node\Entity\Node;
use Drupal\vactory_dashboard\Constants\DashboardConstants;
use Drupal\vactory_dashboard\Service\NodeService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\vactory_dashboard\Service\MetatagService;
use Drupal\token\Token;
use Drupal\vactory_dashboard\Service\PreviewUrlService;
use Drupal\vactory_dashboard\Service\AliasValidationService;
use Drupal\path_alias\AliasManagerInterface;
use Drupal\pathauto\PathautoState;
use Drupal\vactory_dashboard\Http\EditedLanguage;

/**
 * Controller for the node dashboard.
 */
class DashboardNodeController extends ControllerBase {

  /**
   * The preview URL service.
   *
   * Used to generate or retrieve preview URLs for nodes or other entities.
   *
   * @var \Drupal\vactory_dashboard\Service\PreviewUrlService
   */
  protected $previewUrlService;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The metatag service.
   *
   * @var \Drupal\vactory_dashboard\Service\MetatagService
   */
  protected $metatagService;

  /**
   * Le service AliasManager.
   *
   * @var \Drupal\Core\Path\AliasManagerInterface
   */
  protected $aliasManager;

  /**
   * The token service.
   *
   * @var \Drupal\token\Token
   */
  protected $tokenService;

  /**
   * The node service.
   *
   * @var \Drupal\vactory_dashboard\Service\NodeService
   */
  protected $nodeService;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The alias validation service.
   *
   * @var \Drupal\vactory_dashboard\Service\AliasValidationService
   */
  protected AliasValidationService $aliasValidationService;

  /**
   * Constructs a new DashboardUsersController object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\vactory_dashboard\Service\MetatagService $metatag_service
   *   The metatag service.
   * @param \Drupal\token\Token $tokenService
   *   The token service.
   * @param \Drupal\vactory_dashboard\Service\PreviewUrlService $previewUrlService
   *   The preview URL service.
   * @param \Drupal\path_alias\AliasManagerInterface $alias_manager
   *   The alias manager.
   * @param \Drupal\vactory_dashboard\Service\NodeService $node_service
   *   The node service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    EntityFieldManagerInterface $entity_field_manager,
    MetatagService $metatag_service,
    Token $tokenService,
    PreviewUrlService $previewUrlService,
    AliasManagerInterface $alias_manager,
    NodeService $node_service,
    ConfigFactoryInterface $config_factory,
    AliasValidationService $alias_validation_service
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->entityFieldManager = $entity_field_manager;
    $this->metatagService = $metatag_service;
    $this->tokenService = $tokenService;
    $this->previewUrlService = $previewUrlService;
    $this->aliasManager = $alias_manager;
    $this->nodeService = $node_service;
    $this->configFactory = $config_factory;
    $this->aliasValidationService = $alias_validation_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('entity_field.manager'),
      $container->get('vactory_dashboard.metatag_service'),
      $container->get('token'),
      $container->get('vactory_dashboard.preview_url'),
      $container->get('path_alias.manager'),
      $container->get('vactory_dashboard.node_service'),
      $container->get('config.factory'),
      $container->get('vactory_dashboard.alias_validation')
    );
  }

  /**
   * Returns the content types dashboard page.
   *
   * @return array
   *   A render array for the content types dashboard.
   */
  public function content($bundle) {
    // Get bundle label.
    $bundle_info = \Drupal::service('entity_type.bundle.info')
      ->getBundleInfo('node')[$bundle];
    $bundle_label = $bundle_info['label'];

    $results = [];
    if (\Drupal::moduleHandler()->moduleExists('entityqueue')) {
      // Load all queues targeting 'node'.
      $queues = EntityQueue::loadMultipleByTargetType("node");

      // Filter queues that target the specific bundle.
      $filtered_queues = array_filter($queues, function($queue) use ($bundle) {
        $settings = $queue->getEntitySettings();
        return isset($settings['handler_settings']['target_bundles']) && in_array($bundle, $settings['handler_settings']['target_bundles']);
      });

      foreach ($filtered_queues as $queue) {
        $entity_subqueue = $this->entityTypeManager->getStorage('entity_subqueue')
          ->load($queue->id());
        $items = $entity_subqueue->get('items')->getValue();
        $results[$queue->id()] = [];
        if (!empty($items)) {
          foreach ($items as $item) {
            $node = Node::load($item['target_id']);
            if ($node) {
              $results[$queue->id()][] = [
                'id' => $item['target_id'],
                'title' => $node->label(),
              ];
            }
          }
        }
      }
    }

    $dynamic_exports = [];
    if (\Drupal::moduleHandler()->moduleExists('vactory_dynamic_import')) {
      // Get all exports.
      $dynamic_exports = $this->entityTypeManager->getStorage('dynamic_import');
      $dynamic_exports = $dynamic_exports->loadByProperties([
        'target_entity' => 'node',
        'target_bundle' => $bundle,
      ]);
      $dynamic_exports = array_map(function($dynamic_export) {
        return $dynamic_export->label();
      }, $dynamic_exports);
    }

    $languages = \Drupal::languageManager()->getLanguages();
    $langs = [];
    foreach ($languages as $lang) {
      $langs[$lang->getId()] = $lang->getName();
    }

    // Get configured limit for the content type
    $config = $this->configFactory->get('vactory_dashboard.advanced.content_types');
    $content_type_limits = $config->get('content_type_limits') ?? [];
    $configured_limit = $content_type_limits[$bundle] ?? 50;

    // Get the content moderation states available for this bundle, so the
    // dashboard listing can offer a publication-status filter.
    $moderation_states = [];
    if (\Drupal::moduleHandler()->moduleExists('content_moderation')) {
      $workflows = $this->entityTypeManager->getStorage('workflow')->loadMultiple();
      foreach ($workflows as $workflow) {
        $type_plugin = $workflow->getTypePlugin();
        if ($type_plugin->getPluginId() !== 'content_moderation') {
          continue;
        }
        if (!in_array('node', $type_plugin->getEntityTypes(), TRUE)) {
          continue;
        }
        if (!in_array($bundle, $type_plugin->getBundlesForEntityType('node'), TRUE)) {
          continue;
        }
        foreach ($type_plugin->getStates() as $state_id => $state) {
          $moderation_states[$state_id] = $state->label();
        }
        break;
      }
    }

    return [
      '#theme' => 'vactory_dashboard_content_types',
      '#id' => $bundle,
      '#bundle_label' => $bundle_label,
      '#entity_queues' => $results,
      '#dynamic_exports' => $dynamic_exports,
      '#taxonomies' => $this->nodeService->getReferencedTaxonomies($bundle),
      '#langs' => $langs,
      '#has_metatag' => array_key_exists('field_vactory_meta_tags', $this->entityFieldManager->getFieldDefinitions('node', $bundle)),
      '#configured_limit' => $configured_limit,
      '#moderation_states' => $moderation_states,
    ];
  }

  /**
   * Get data for the content types dashboard.
   *
   * @param string $bundle
   *   The bundle name.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   A JSON response containing the data.
   */
  public function getData($bundle, Request $request) {
    // Get configured limit for the content type
    $config = $this->configFactory->get('vactory_dashboard.advanced.content_types');
    $content_type_limits = $config->get('content_type_limits') ?? [];
    $default_limit = $content_type_limits[$bundle] ?? 50;

    // Get pagination parameters.
    $page = max(1, (int) $request->query->get('page', 1));
    $limit = max(1, (int) $request->query->get('limit', $default_limit));
    $limit = max(1, (int) $request->query->get('limit', 10));
    $search = $request->query->get('search', '');
    $status = $request->query->get('status', '');
    $offset = ($page - 1) * $limit;

    // Build the query.
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', $bundle)
      ->accessCheck(TRUE)
      ->sort('created', 'DESC')
      ->sort('nid', 'DESC')
      ->latestRevision();

    // Add search condition if search term is provided.
    if (!empty($search)) {
      $group = $query->orConditionGroup()
        ->condition('title', '%' . $search . '%', 'LIKE')
        ->condition('body', '%' . $search . '%', 'LIKE');
      $query->condition($group);
    }

    // Add publication-status condition.
    if (!empty($status)) {
      if (\Drupal::moduleHandler()->moduleExists('content_moderation')) {
        // Nodes whose current moderation state matches the requested one.
        $moderation_ids = $this->entityTypeManager
          ->getStorage('content_moderation_state')
          ->getQuery()
          ->condition('moderation_state', $status)
          ->condition('content_entity_type_id', 'node')
          ->accessCheck(TRUE)
          ->execute();

        $nids = [];
        if (!empty($moderation_ids)) {
          $states = $this->entityTypeManager
            ->getStorage('content_moderation_state')
            ->loadMultiple($moderation_ids);
          foreach ($states as $state) {
            $node_bundle = \Drupal::database()
              ->select('node_field_data', 'nfd')
              ->fields('nfd', ['type'])
              ->condition('nfd.nid', $state->get('content_entity_id')->value)
              ->range(0, 1)
              ->execute()
              ->fetchField();
            if ($node_bundle === $bundle) {
              $nids[] = $state->get('content_entity_id')->value;
            }
          }
        }

        // Fall back to the node status flag for nodes with no moderation
        // record (e.g. created before moderation was enabled).
        if ($status === 'published' || $status === 'draft') {
          $node_query = \Drupal::database()->select('node_field_data', 'nfd');
          $node_query->leftJoin(
            'content_moderation_state_field_data',
            'cms',
            'nfd.nid = cms.content_entity_id AND cms.content_entity_type_id = :type',
            [':type' => 'node']
          );
          $node_query->fields('nfd', ['nid']);
          $node_query->condition('nfd.type', $bundle);
          $node_query->isNull('cms.content_entity_id');
          $node_query->condition('nfd.status', $status === 'published' ? 1 : 0);
          $nids = array_merge($nids, $node_query->execute()->fetchCol());
        }

        // Constrain the entity query to the matching node ids (or none).
        $query->condition('nid', !empty($nids) ? array_unique($nids) : [-1], 'IN');
      }
      else {
        $query->condition('status', $status === 'published' ? 1 : 0);
      }
    }

    // Get total count before adding range
    $total_query = clone $query;
    $total = $total_query->count()->execute();

    // Add pagination
    $query->range($offset, $limit);

    // Execute query
    $nids = $query->execute();
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($nids);

    // Format the data
    $data = [];
    foreach ($nodes as $node) {
      $metatags = [];
      $raw_metatags = $this->metatagService->prepareMetatags($node);

      $allowed_keys = [
        'title',
        'description',
        'canonical_url',
        'og_url',
        'og_image',
        'og_title',
        'og_description',
      ];
      foreach ($raw_metatags as $key => $value) {
        if (!in_array($key, $allowed_keys)) {
          continue;
        }

        $resolved = is_string($value)
          ? $this->tokenService->replace($value, ['node' => $node])
          : $value;

        $type = 'text';
        if (in_array($key, ['description', 'og_description'])) {
          $type = 'textarea';
        }
        elseif (in_array($key, [
          'og_image',
          'og_image_url',
          'og_image_secure_url',
        ])) {
          $type = 'image';
        }

        $metatags[$key] = [
          'raw' => $value,
          'resolved' => $resolved,
          'type' => $type,
        ];
      }

      $data[] = [
        'id' => $node->id(),
        'title' => $node->label(),
        'summary' => $node->hasField('node_summary') ? $node->get('node_summary')->value ?? '' : '',
        'author' => $node->getOwner() ? $node->getOwner()
          ->getDisplayName() : '',
        'created' => $node->getCreatedTime(),
        'changed' => $node->getChangedTime(),
        'status' => (bool) $node->isPublished(),
        'moderation' => $this->nodeService->getModerationStateInfo($node),
        'language' => $node->language()->getId(),
        'langague_label' => $node->language()->getName(),
        'alias' => $this->previewUrlService->getPreviewUrl($node),
        'delete_url' => $this->urlWithCsrfToken(Url::fromRoute('vactory_dashboard.node.delete', [
          'bundle' => $bundle,
          'nid' => $node->id(),
        ], ['language' => $node->language()])),
        'edit_url' => Url::fromRoute('vactory_dashboard.node.edit', [
          'bundle' => $bundle,
          'nid' => $node->id(),
        ], ['language' => $node->language()])->toString(),
        'metatags' => $metatags,
      ];
    }

    // Calculate total pages.
    $total_pages = ceil($total / $limit);

    return new JsonResponse([
      'data' => $data,
      'total' => $total,
      'page' => $page,
      'pages' => $total_pages,
      'limit' => $limit,
    ]);
  }

  /**
   * Returns the node add form page.
   *
   * @param string $bundle
   *   The node bundle.
   *
   * @return array
   *   A render array for the node add form.
   */
  public function add($bundle) {
    // Get current language
    $current_language = \Drupal::languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_URL)
      ->getId();

    // Get enabled languages from our custom configuration.
    $config = \Drupal::config('vactory_dashboard.global.settings');
    $languages_display_format = $config->get('display_format');
    $languages = \Drupal::languageManager()->getLanguages();
    $available_languages_list = [];

    foreach ($languages as $language) {
      $lang_id = $language->getId();
      $available_languages_list[] = [
        'id' => $lang_id,
        'url' => Url::fromRoute('vactory_dashboard.node.add', 
                ['bundle' => $bundle], 
                ['language' => $language])->toString(),
      ];
    }

    // Get bundle fields.
    $fields = $this->nodeService->getBundleFields($bundle);

    // Check bundle if has a paragraphs field (field_vactory_paragraphs) with a dynamic field.
    $has_paragraphs_field = $this->nodeService->hasParagraphsField($fields);

    // Get bundle label.
    $bundle_info = \Drupal::service('entity_type.bundle.info')
      ->getBundleInfo('node')[$bundle];
    $bundle_label = $bundle_info['label'];

    $paragraph_flags = $this->nodeService->isParagraphTypeEnabled($bundle);

    // Check if any field is a Google Map field
    $has_google_map_field = FALSE;
    foreach ($fields as $field) {
      if (isset($field['type']) && $field['type'] === 'vactory_google_map_field') {
        $has_google_map_field = TRUE;
        break;
      }
    }

    $render_array = [
      //'#theme' => 'vactory_dashboard_node_add',
      '#theme' => 'vactory_dashboard_node_add',
      '#type' => 'not_page',
      '#has_paragraphs_field' => $has_paragraphs_field,
      '#language' => $current_language,
      '#node_default_lang' => $current_language,
      '#available_languages' => $available_languages_list,
      '#languages_display_format' => $languages_display_format,
      '#bundle' => $bundle,
      '#bundle_label' => $bundle_label,
      '#fields' => $fields,
      '#banner' => $this->nodeService->getBannerConfiguration($bundle),
      '#domain_access_enabled' => \Drupal::moduleHandler()->moduleExists('domain_access'),
      '#anchor' => \Drupal::moduleHandler()->moduleExists('vactory_anchor'),
      '#search_api_exclude_entity_enabled' => isset($fields['field_exclude_from_search']),
      '#xmlsitemap_enabled' => \Drupal::moduleHandler()->moduleExists('xmlsitemap') ? [
        'status' => xmlsitemap_get_status_options(1),
        'priority' => xmlsitemap_get_priority_options(0.5),
        'changefreq' => xmlsitemap_get_changefreq_options(),
      ] : [],
      ...$this->nodeService->getSchedulerRenderSettings($bundle, NULL, $current_language),
      ...$paragraph_flags,
      '#moderation' => $this->nodeService->getModerationData(Node::create(['type' => $bundle])),
    ];

    // Attach Google Maps API library if needed
    if ($has_google_map_field) {
      $render_array['#attached']['library'][] = 'vactory_dashboard/google-maps-api';
    }

    return $render_array;
  }

  /**
   * Returns the node add form page.
   *
   * @param string $bundle
   *   The node bundle.
   *
   * @return array
   *   A render array for the node add form.
   */
  public function edit($bundle, $nid) {
    $vid = $this->entityTypeManager
      ->getStorage('node')
      ->getLatestRevisionId($nid);

    /** @var \Drupal\node\Entity\Node $node */
    $node = $this->entityTypeManager->getStorage('node')->loadRevision($vid);
    if (!$node) {
      throw new NotFoundHttpException('Node not found');
    }

    // Get current language.
    $current_language = \Drupal::languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_URL)
      ->getId();

    // Get node translation by current language
    $has_translation = $node->hasTranslation($current_language);
    if (!$has_translation) {
      return $this->redirect('vactory_dashboard.node.translate', [
        'bundle' => $bundle,
        'nid' => $node->id(),
      ]);
    }

    $node_translation = $node->getTranslation($current_language);
    $meta_tags = $this->metatagService->prepareMetatags($node_translation ?? $node);

    // Get enabled languages from our custom configuration.
    $config = \Drupal::config('vactory_dashboard.global.settings');
    $languages_display_format = $config->get('display_format');
    // Get existing translations.
    $existing_translations = $node->getTranslationLanguages();

    $languages = \Drupal::languageManager()->getLanguages();
    $available_languages_list = [];

    foreach ($languages as $language) {
      $lang_id = $language->getId();
      $has_existing_translation = array_key_exists($lang_id, $existing_translations);
      $available_languages_list[] = [
        'id' => $lang_id,
        'url' => $has_existing_translation 
          ? '/' . $lang_id . '/admin/dashboard/' . $bundle . '/edit/' . $nid 
          : '/' . $lang_id . '/admin/dashboard/' . $bundle . '/edit/' . $nid . '/add/translation',
        'has_translation' => $has_existing_translation,
      ];
    }

    // Get bundle fields.
    $fields = $this->nodeService->getBundleFields($bundle, count($available_languages_list));
    $node_data = $this->nodeService->processNode($node_translation ?? $node, $fields);
    $fields = $this->nodeService->attachCrossContentOptions($fields, $node_data);

    // Check bundle if has a paragraphs field (field_vactory_paragraphs) with a dynamic field.
    $has_paragraphs_field = $this->nodeService->hasParagraphsField($fields);

    // Get bundle label.
    $bundle_info = \Drupal::service('entity_type.bundle.info')
      ->getBundleInfo('node')[$bundle];
    $bundle_label = $bundle_info['label'];

    $paragraph_flags = $this->nodeService->isParagraphTypeEnabled($bundle);

    // Check if any field is a Google Map field
    $has_google_map_field = FALSE;
    foreach ($fields as $field) {
      if (isset($field['type']) && $field['type'] === 'vactory_google_map_field') {
        $has_google_map_field = TRUE;
        break;
      }
    }

    $render_array = [
      // '#theme' => 'vactory_dashboard_node_edit',
      '#theme' => 'vactory_dashboard_node_edit',
      '#type' => 'not_page',
      '#has_paragraphs_field' => $has_paragraphs_field,
      '#alias' => $this->previewUrlService->getPreviewUrl($node),
      '#node' => $node_data,
      '#language' => $node_translation ? $node_translation->language()
        ->getId() : $node->language()->getId(),
      '#node_default_lang' => $node->language()->getId(),
      '#available_languages' => $available_languages_list,
      '#languages_display_format' => $languages_display_format,
      '#bundle' => $bundle,
      '#has_seo' => $node->hasField('field_vactory_meta_tags'),
      '#changed' => $node_translation ? $node_translation->get('changed')->value : $node->get('changed')->value,
      '#nid' => $nid,
      '#status' => $node_translation ? $node_translation->get('status')->value : $node->get('status')->value,
      '#bundle_label' => $bundle_label,
      '#fields' => $fields,
      '#has_translation' => $node_translation ? TRUE : FALSE,
      '#meta_tags' => $meta_tags,
      '#banner' => $this->nodeService->getBannerConfiguration($bundle),
      '#domain_access_enabled' => \Drupal::moduleHandler()->moduleExists('domain_access'),
      '#anchor' => \Drupal::moduleHandler()->moduleExists('vactory_anchor'),
      '#search_api_exclude_entity_enabled' => isset($fields['field_exclude_from_search']),
      '#xmlsitemap_enabled' => \Drupal::moduleHandler()->moduleExists('xmlsitemap') ? [
        'status' => xmlsitemap_get_status_options(1),
        'priority' => xmlsitemap_get_priority_options(0.5),
        'changefreq' => xmlsitemap_get_changefreq_options(),
      ] : [],
      ...$this->nodeService->getSchedulerRenderSettings($bundle, $node_translation ?? $node),
      ...$paragraph_flags,
      '#moderation' => $this->nodeService->getModerationData($node_translation ?? $node),
    ];

    // Attach Google Maps API library if needed
    if ($has_google_map_field) {
      $render_array['#attached']['library'][] = 'vactory_dashboard/google-maps-api';
    }

    return $render_array;
  }

  /**
   * Returns the node add form page.
   *
   * @param string $bundle
   *   The node bundle.
   *
   * @return array
   *   A render array for the node add form.
   */
  public function translate($bundle, $nid) {
    $vid = $this->entityTypeManager
      ->getStorage('node')
      ->getLatestRevisionId($nid);

    /** @var \Drupal\node\Entity\Node $node */
    $node = $this->entityTypeManager->getStorage('node')->loadRevision($vid);
    if (!$node) {
      throw new NotFoundHttpException('Node not found');
    }

    // Get current language.
    $current_language = \Drupal::languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_URL)
      ->getId();
    // Get node translation by current language
    try {
      if ($node->hasTranslation($current_language)) {
        return $this->redirect('vactory_dashboard.node.edit', [
          'bundle' => $bundle,
          'nid' => $node->id(),
        ]);
      }
    }
    catch (\Exception $e) {
    }

    // Get enabled languages from our configuration.
    $config = \Drupal::config('vactory_dashboard.global.settings');
    $languages_display_format = $config->get('display_format');

    // Get existing translations.
    $existing_translations = $node->getTranslationLanguages();

    $languages = \Drupal::languageManager()->getLanguages();
    $available_languages_list = [];

    foreach ($languages as $language) {
      $lang_id = $language->getId();
      $has_existing_translation = array_key_exists($lang_id, $existing_translations);

      $available_languages_list[] = [
        'id' => $lang_id,
        'url' => $has_existing_translation 
          ? '/' . $lang_id . '/admin/dashboard/' . $bundle . '/edit/' . $nid 
          : '/' . $lang_id . '/admin/dashboard/' . $bundle . '/edit/' . $nid . '/add/translation',
        'has_translation' => $has_existing_translation,
      ];
    }

    // Get bundle fields.
    $fields = $this->nodeService->getBundleFields($bundle, count($available_languages_list));
    $node_data = $this->nodeService->processNode($node, $fields);
    $fields = $this->nodeService->attachCrossContentOptions($fields, $node_data);

    // Check bundle if has a paragraphs field (field_vactory_paragraphs) with a dynamic field.
    $has_paragraphs_field = $this->nodeService->hasParagraphsField($fields);

    // Get bundle label.
    $bundle_info = \Drupal::service('entity_type.bundle.info')
      ->getBundleInfo('node')[$bundle];
    $bundle_label = $bundle_info['label'];

    $meta_tags = $this->metatagService->prepareMetatags($node);

    $paragraph_flags = $this->nodeService->isParagraphTypeEnabled($bundle);

    // Check if any field is a Google Map field
    $has_google_map_field = FALSE;
    foreach ($fields as $field) {
      if (isset($field['type']) && $field['type'] === 'vactory_google_map_field') {
        $has_google_map_field = TRUE;
        break;
      }
    }

    $render_array = [
      '#theme' => 'vactory_dashboard_node_edit',
      '#type' => 'not_page',
      '#has_paragraphs_field' => $has_paragraphs_field,
      '#node' => $node_data,
      '#language' => $current_language,
      '#node_default_lang' => $node->language()->getId(),
      '#available_languages' => $available_languages_list,
      '#languages_display_format' => $languages_display_format,
      '#bundle' => $bundle,
      '#nid' => $nid,
      '#status' => $node->get('status')->value,
      '#bundle_label' => $bundle_label,
      '#fields' => $fields,
      '#has_translation' => FALSE,
      '#banner' => $this->nodeService->getBannerConfiguration($bundle),
      '#meta_tags' => $meta_tags,
      '#domain_access_enabled' => \Drupal::moduleHandler()->moduleExists('domain_access'),
      '#anchor' => \Drupal::moduleHandler()->moduleExists('vactory_anchor'),
      '#search_api_exclude_entity_enabled' => isset($fields['field_exclude_from_search']),
      '#xmlsitemap_enabled' => \Drupal::moduleHandler()->moduleExists('xmlsitemap') ? [
        'status' => xmlsitemap_get_status_options(1),
        'priority' => xmlsitemap_get_priority_options(0.5),
        'changefreq' => xmlsitemap_get_changefreq_options(),
      ] : [],
      ...$this->nodeService->getSchedulerRenderSettings($bundle, $node),
      ...$paragraph_flags,
      '#moderation' => $this->nodeService->getModerationData($node),
    ];

    // Attach Google Maps API library if needed
    if ($has_google_map_field) {
      $render_array['#attached']['library'][] = 'vactory_dashboard/google-maps-api';
    }

    return $render_array;
  }

  /**
   * Save node endpoint.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response.
   */
  public function save($bundle, Request $request) {
    try {
      $data = Json::decode($request->getContent());
      // The route access is checked on its content type: the node is of that
      // type.
      if (($data['bundle'] ?? NULL) !== $bundle) {
        throw new \InvalidArgumentException('The content type does not match the route.');
      }

      $status = $data['status'] ?? TRUE;

      $language = $data['language'] ?? \Drupal::languageManager()
        ->getCurrentLanguage(LanguageInterface::TYPE_URL)
        ->getId();

      // Resolve the optional URL alias: empty means let pathauto generate one.
      $alias = isset($data['alias']) ? trim($data['alias']) : '';

      // Create node
      $node = Node::create([
        'type' => $data['bundle'],
        'langcode' => $language,
        'path' => [
          'pathauto' => $alias === '' ? PathautoState::CREATE : PathautoState::SKIP,
          'alias' => $alias === '' ? '' : '/' . ltrim($alias, '/'),
        ],
      ]);

      $seo = $data['seo'] ?? [];

      $blocks = $data['blocks'] ?? [];

      $banner = $data['banner'] ?? [];

      $moderation = $this->nodeService->getModerationData($node);
      if ($moderation['enabled']) {
        // Moderated bundle: apply the submitted state, let content_moderation
        // derive the published status from it.
        $moderation_state = $data['moderation_state'] ?? NULL;
        if (empty($moderation_state)) {
          $moderation_state = $moderation['current_state'] ?? NULL;
        }
        if (!empty($moderation_state)) {
          $allowed_ids = array_column($moderation['states'], 'id');
          if (!in_array($moderation_state, $allowed_ids, TRUE)) {
            return new JsonResponse([
              'status' => 'error',
              'message' => $this->t('Invalid moderation state: @state', ['@state' => $moderation_state]),
            ], 400);
          }
          $node->set('moderation_state', $moderation_state);
        }
      }
      else {
        $node->set('status', $status);
      }

      // Get field definitions for type checking
      $field_definitions = $node->getFieldDefinitions();

      // Set field values
      foreach ($data['fields'] as $field_name => $field_value) {
        if (!$node->hasField($field_name)) {
          continue;
        }

        // Handle Google Map field type
        if (isset($field_definitions[$field_name]) &&
            $field_definitions[$field_name]->getType() === 'vactory_google_map_field') {
          // Check if lat and lng are valid numbers (including 0 and negative values)
          $has_lat = isset($field_value['lat']) && (is_numeric($field_value['lat']) || $field_value['lat'] === 0);
          $has_lng = isset($field_value['lng']) && (is_numeric($field_value['lng']) || $field_value['lng'] === 0);

          if (is_array($field_value) && $has_lat && $has_lng) {
            // Note: Frontend uses 'lng' but database column is 'lon'
            $map_data = [
              'lat' => (float) $field_value['lat'],
              'lon' => (float) $field_value['lng'],  // Convert lng to lon for database
              'zoom' => (int) ($field_value['zoom'] ?? 10),
              'type' => $field_value['type'] ?? 'roadmap',
            ];
            $node->set($field_name, $map_data);
          } else {
            // Clear the field if coordinates are empty
            $node->set($field_name, NULL);
          }
          continue;
        }

        // Handle Link field type with attributes.
        if (isset($field_definitions[$field_name]) &&
            $field_definitions[$field_name]->getType() === 'link') {
          if (is_array($field_value) && isset($field_value['uri'])) {
            $link_data = [
              'uri' => $field_value['uri'],
              'title' => $field_value['title'] ?? '',
            ];
            // Add attributes if present.
            if (!empty($field_value['attributes'])) {
              $attributes = array_filter($field_value['attributes'], function($v) {
                return $v !== '' && $v !== null;
              });
              if (!empty($attributes)) {
                $link_data['options']['attributes'] = $attributes;
              }
            }
            $node->set($field_name, $link_data);
          } else {
            $node->set($field_name, NULL);
          }
          continue;
        }

        // Handle Date range field type: normalize datetime-local input
        // values (no seconds) to Drupal's expected storage format, and
        // convert from the site's local timezone to UTC storage (fields
        // are always stored in UTC; datetime-local inputs use local time).
        if (isset($field_definitions[$field_name]) &&
            $field_definitions[$field_name]->getType() === 'daterange') {
          if (is_array($field_value) && !empty($field_value['value'])) {
            $is_datetime = ($field_definitions[$field_name]->getSettings()['datetime_type'] ?? 'date') === 'datetime';
            $to_utc = function ($value) use ($is_datetime) {
              if (empty($value)) {
                return NULL;
              }
              if (strlen($value) === 16) {
                $value .= ':00';
              }
              if (!$is_datetime) {
                return $value;
              }
              $date = \DateTime::createFromFormat(DateTimeItemInterface::DATETIME_STORAGE_FORMAT, $value, new \DateTimeZone(date_default_timezone_get()));
              if (!$date) {
                return $value;
              }
              $date->setTimezone(new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE));
              return $date->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
            };
            $node->set($field_name, [
              'value' => $to_utc($field_value['value']),
              'end_value' => $to_utc($field_value['end_value'] ?? NULL),
            ]);
          }
          else {
            $node->set($field_name, NULL);
          }
          continue;
        }

        if ($field_name === "field_contenu_lie" && is_array($field_value)) {
          $node->set($field_name, implode(" ", $field_value));
          continue;
        }

        if (is_array($field_value) && isset($field_value['url'], $field_value['id'])) {
          // Check if this is an image field with alt/title
          if (isset($field_value['alt']) || isset($field_value['title'])) {
            // Image field type - save with alt and title
            $image_data = [
              'target_id' => $field_value['id'],
            ];
            if (isset($field_value['alt'])) {
              $image_data['alt'] = $field_value['alt'];
            }
            if (isset($field_value['title'])) {
              $image_data['title'] = $field_value['title'];
            }
            $node->set($field_name, $image_data);
          }
          else {
            // Media entity field - just save the ID
            $node->set($field_name, $field_value['id']);
          }
          continue;
        }

        if (is_array($field_value) && isset($field_value['value'], $field_value['end_value'])) {
          if ($field_value['end_value'] < $field_value['value']) {
            throw new \Exception('End date cannot be before start date');
          }
          $node->set($field_name, $field_value);
          continue;
        }

        if (is_string($field_value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $field_value)) {
          $timezone = new \DateTimeZone(date_default_timezone_get());
          $date = \DateTime::createFromFormat('Y-m-d\TH:i', $field_value, $timezone);

          if ($date !== false) {
            $date->setTimezone(new \DateTimeZone('UTC'));
            $node->set($field_name, $date->format('Y-m-d\TH:i:s'));
            continue;
          }
        }

        // Handle autocomplete fields (entity references) - array of {id, label}
        if (is_array($field_value) && !empty($field_value)) {
          $first_item = reset($field_value);
          if (is_array($first_item) && isset($first_item['id']) && isset($first_item['label'])) {
            // Extract just the IDs
            $ids = array_map(function($item) {
              return $item['id'];
            }, $field_value);
            $node->set($field_name, $ids);
            continue;
          }
        }

        // Handle social media links field.
        if (isset($field_definitions[$field_name]) &&
          $field_definitions[$field_name]->getType() === 'social_media_links_field' &&
          is_array($field_value)) {
          $node->set(
            $field_name,
            $this->prepareSocialMediaLinksFieldValue($bundle, $field_name, $field_value)
          );
          continue;
        }

        if ($field_value) {
          $node->set($field_name, $field_value);
        }
      }

      if ($node->hasField('field_vactory_paragraphs')) {
        $this->nodeService->saveParagraphsInNode($node, $blocks, $language);
      }

      $this->nodeService->saveBannerInNode($node, $banner);

      // Save SEO fields if they exist.
      if (!empty($seo) && $node->hasField('field_vactory_meta_tags')) {
        // Mettre à jour les meta tags avec les valeurs fournies dans $seo.
        foreach (DashboardConstants::METATAGS_KEYS as $key) {
          if (isset($seo[$key])) {
            $meta_tags[$key] = $seo[$key];
          }
        }
        // Remplace 'field_meta_tags' par le nom exact du champ metatag sur ton nœud.
        $node->set('field_vactory_meta_tags', serialize($meta_tags));
      }

      // Save scheduler fields if they exist and have values.
      $scheduler = $data['scheduler'] ?? [];
      if ($scheduler_error = vactory_dashboard_scheduler_dates_error($node, $scheduler)) {
        return new JsonResponse(['message' => $scheduler_error], 422);
      }
      if (!empty($scheduler['publish_on']) && $node->hasField('publish_on')) {
        $node->set('publish_on', strtotime($scheduler['publish_on']));
      }

      if (!empty($scheduler['unpublish_on']) && $node->hasField('unpublish_on')) {
        $node->set('unpublish_on', strtotime($scheduler['unpublish_on']));
      }
      $this->nodeService->saveSchedulerModerationFields($node, $scheduler);

      $node->isNew();
      $node->save();

      // Save XML Sitemap settings after node is saved.
      if (isset($data['xmlsitemap'])) {
        $this->nodeService->saveXmlSitemap($node, $data['xmlsitemap']);
      }

      return new JsonResponse([
        'message' => $this->t('Node created successfully'),
        'nid' => $node->id(),
        'list' => Url::fromRoute('vactory_dashboard.content_types', ['bundle' => $bundle])
          ->toString(),
      ]);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'message' => $this->t('Error while creating node'),
      ], 400);
    }
  }

  /**
   * Save edit.
   */
  public function saveEdit($bundle, $nid, Request $request) {
    try {
      // Get the request content
      $content = json_decode($request->getContent(), TRUE);
      if (empty($content) || !is_array($content)) {
        throw new \Exception('Invalid request data');
      }

      $seo = $content['seo'] ?? [];

      // Extract data from request.
      $node_default_lang = NULL;
      // The language checked by the route access.
      $language = EditedLanguage::fromRequest($request, $this->languageManager());

      $has_translation = $content['has_translation'] ?? TRUE;

      $has_translation = $has_translation !== "" ? $has_translation : FALSE;

      $status = $content['status'] ?? TRUE;

      $blocks = $content['blocks'] ?? [];

      $client_changed = $content['changed'] ?? NULL;

      $banner = $content['banner'] ?? NULL;

      // Load node by nid.
      if ($nid) {
        $vid = $this->entityTypeManager
          ->getStorage('node')
          ->getLatestRevisionId($nid);

        /** @var \Drupal\node\Entity\Node $node */
        $node = $this->entityTypeManager->getStorage('node')
          ->loadRevision($vid);
        if (!$node) {
          throw new \Exception('Node not found');
        }
        $node_default_lang = $node->language()->getId();
      }
      if (!$has_translation) {
        $node->addTranslation($language);
      }

      $current_changed = $node->getTranslation($language)->getChangedTime();

      if ($client_changed && $client_changed != $current_changed) {
        return new JsonResponse([
          'message' => $this->t('The node has been modified by another user. Please reload before saving.'),
          'code' => 409,
        ], 409);
      }

      $translation = $node->getTranslation($language);
      $moderation = $this->nodeService->getModerationData($translation);

      if ($moderation['enabled']) {
        // Moderated bundle: apply the submitted state, let content_moderation
        // derive the published status from it.
        $moderation_state = $content['moderation_state'] ?? NULL;
        if (!empty($moderation_state)) {
          $allowed_ids = array_column($moderation['states'], 'id');
          if (!in_array($moderation_state, $allowed_ids, TRUE)) {
            return new JsonResponse([
              'message' => $this->t('Invalid moderation state: @state', ['@state' => $moderation_state]),
            ], 400);
          }
          $translation->set('moderation_state', $moderation_state);
        }
      }
      else {
        // Non-moderated bundle: keep the legacy published checkbox behavior.
        $translation->set('status', $status);
      }

      // Update the submitted alias.
      if (array_key_exists('alias', $content)) {
        $alias = trim($content['alias'] ?? '');
        if (!empty($alias)) {
          $this->aliasValidationService->validate($alias, $node->id());
          // Set the alias through the path field so the existing path_alias
          // entity (pid) is updated on save instead of creating a duplicate.
          $translation->path->alias = '/' . ltrim($alias, '/');
          $translation->path->pathauto = PathautoState::SKIP;
        }
        else {
          // Empty alias - let pathauto generate one.
          $translation->path->pathauto = PathautoState::CREATE;
        }
      }

      // Get field definitions for type checking
      $field_definitions = $node->getFieldDefinitions();

      foreach ($content['fields'] as $field_name => $field_value) {
        if (!$node->hasField($field_name)) {
          continue;
        }

        // Handle Google Map field type
        if (isset($field_definitions[$field_name]) &&
            $field_definitions[$field_name]->getType() === 'vactory_google_map_field') {
          // Check if lat and lng are valid numbers (including 0 and negative values)
          $has_lat = isset($field_value['lat']) && (is_numeric($field_value['lat']) || $field_value['lat'] === 0);
          $has_lng = isset($field_value['lng']) && (is_numeric($field_value['lng']) || $field_value['lng'] === 0);

          if (is_array($field_value) && $has_lat && $has_lng) {
            // Note: Frontend uses 'lng' but database column is 'lon'
            $map_data = [
              'lat' => (float) $field_value['lat'],
              'lon' => (float) $field_value['lng'],  // Convert lng to lon for database
              'zoom' => (int) ($field_value['zoom'] ?? 10),
              'type' => $field_value['type'] ?? 'roadmap',
            ];
            $node->getTranslation($language)->set($field_name, $map_data);
          } else {
            // Clear the field if coordinates are empty
            $node->getTranslation($language)->set($field_name, NULL);
          }
          continue;
        }

        // Handle Link field type with attributes.
        if (isset($field_definitions[$field_name]) &&
            $field_definitions[$field_name]->getType() === 'link') {
          if (is_array($field_value) && isset($field_value['uri'])) {
            $link_data = [
              'uri' => $field_value['uri'],
              'title' => $field_value['title'] ?? '',
            ];
            // Add attributes if present.
            if (!empty($field_value['attributes'])) {
              $attributes = array_filter($field_value['attributes'], function($v) {
                return $v !== '' && $v !== null;
              });
              if (!empty($attributes)) {
                $link_data['options']['attributes'] = $attributes;
              }
            }
            $node->getTranslation($language)->set($field_name, $link_data);
          } else {
            $node->getTranslation($language)->set($field_name, NULL);
          }
          continue;
        }

        // Handle Date range field type: normalize datetime-local input
        // values (no seconds) to Drupal's expected storage format, and
        // convert from the site's local timezone to UTC storage (fields
        // are always stored in UTC; datetime-local inputs use local time).
        if (isset($field_definitions[$field_name]) &&
            $field_definitions[$field_name]->getType() === 'daterange') {
          if (is_array($field_value) && !empty($field_value['value'])) {
            $is_datetime = ($field_definitions[$field_name]->getSettings()['datetime_type'] ?? 'date') === 'datetime';
            $to_utc = function ($value) use ($is_datetime) {
              if (empty($value)) {
                return NULL;
              }
              if (strlen($value) === 16) {
                $value .= ':00';
              }
              if (!$is_datetime) {
                return $value;
              }
              $date = \DateTime::createFromFormat(DateTimeItemInterface::DATETIME_STORAGE_FORMAT, $value, new \DateTimeZone(date_default_timezone_get()));
              if (!$date) {
                return $value;
              }
              $date->setTimezone(new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE));
              return $date->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
            };
            $node->getTranslation($language)->set($field_name, [
              'value' => $to_utc($field_value['value']),
              'end_value' => $to_utc($field_value['end_value'] ?? NULL),
            ]);
          }
          else {
            $node->getTranslation($language)->set($field_name, NULL);
          }
          continue;
        }

        if ($field_name === "field_contenu_lie" && is_array($field_value)) {
          $node->getTranslation($language)
            ->set($field_name, implode(" ", $field_value));
          continue;
        }

        if (is_array($field_value) && isset($field_value['url'], $field_value['id'])) {
          // Check if this is an image field with alt/title
          if (isset($field_value['alt']) || isset($field_value['title'])) {
            // Image field type - save with alt and title
            $image_data = [
              'target_id' => $field_value['id'],
            ];
            if (isset($field_value['alt'])) {
              $image_data['alt'] = $field_value['alt'];
            }
            if (isset($field_value['title'])) {
              $image_data['title'] = $field_value['title'];
            }
            $node->getTranslation($language)
              ->set($field_name, $image_data);
          }
          else {
            // Media entity field - just save the ID
            $node->getTranslation($language)
              ->set($field_name, $field_value['id']);
          }
          continue;
        }

        if (is_array($field_value) && isset($field_value['value'], $field_value['end_value'])) {
          if ($field_value['end_value'] < $field_value['value']) {
            throw new \Exception('End date cannot be before start date');
          }
          $node->getTranslation($language)->set($field_name, $field_value);
          continue;
        }

        if (is_string($field_value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $field_value)) {
          $timezone = new \DateTimeZone(date_default_timezone_get());
          $date = \DateTime::createFromFormat('Y-m-d\TH:i', $field_value, $timezone);

          if ($date !== false) {
            $date->setTimezone(new \DateTimeZone('UTC'));
            $node->getTranslation($language)->set($field_name, $date->format('Y-m-d\TH:i:s'));
            continue;
          }
        }

        // Handle autocomplete fields (entity references) - array of {id, label}
        if (is_array($field_value) && !empty($field_value)) {
          $first_item = reset($field_value);
          if (is_array($first_item) && isset($first_item['id']) && isset($first_item['label'])) {
            // Extract just the IDs
            $ids = array_map(function($item) {
              return $item['id'];
            }, $field_value);
            $node->getTranslation($language)->set($field_name, $ids);
            continue;
          }
        }

        // Handle social media links field.
        if (isset($field_definitions[$field_name]) &&
          $field_definitions[$field_name]->getType() === 'social_media_links_field' &&
          is_array($field_value)) {
          $node->getTranslation($language)->set(
            $field_name,
            $this->prepareSocialMediaLinksFieldValue($bundle, $field_name, $field_value)
          );
          continue;
        }

        if ($field_value || is_array($field_value) || is_bool($field_value)) {
          $node->getTranslation($language)->set($field_name, $field_value);
        }

      }

      $this->nodeService->saveBannerInNode($node->getTranslation($language), $banner);

      // Update SEO fields if they exist
      if (!empty($seo) && $node->hasField('field_vactory_meta_tags')) {
        // Mettre à jour les meta tags avec les valeurs fournies dans $seo.
        foreach (DashboardConstants::METATAGS_KEYS as $key) {
          if (isset($seo[$key])) {
            $meta_tags[$key] = $seo[$key];
          }
        }
        $node->getTranslation($language)
          ->set('field_vactory_meta_tags', serialize($meta_tags));
      }

      // Update blocks/paragraphs if they exist.
      if ($node->hasField('field_vactory_paragraphs')) {
        $this->nodeService->updateParagraphsInNode($node, $blocks, $language, $node_default_lang);
      }

      // Save scheduler fields if they exist and have values.
      $scheduler = $content['scheduler'] ?? [];
      if ($scheduler_error = vactory_dashboard_scheduler_dates_error($node, $scheduler)) {
        return new JsonResponse(['message' => $scheduler_error], 422);
      }
      if (!empty($scheduler['publish_on']) && $node->hasField('publish_on')) {
        $node->getTranslation($language)->set('publish_on', strtotime($scheduler['publish_on']));
      }
      elseif ($node->hasField('publish_on') && isset($scheduler['publish_on']) && $scheduler['publish_on'] === '') {
        $node->getTranslation($language)->set('publish_on', NULL);
      }

      if (!empty($scheduler['unpublish_on']) && $node->hasField('unpublish_on')) {
        $node->getTranslation($language)->set('unpublish_on', strtotime($scheduler['unpublish_on']));
      }
      elseif ($node->hasField('unpublish_on') && isset($scheduler['unpublish_on']) && $scheduler['unpublish_on'] === '') {
        $node->getTranslation($language)->set('unpublish_on', NULL);
      }
      $this->nodeService->saveSchedulerModerationFields($node->getTranslation($language), $scheduler);

      if (!$has_translation && \Drupal::moduleHandler()->moduleExists('pathauto')) {
        \Drupal::service('pathauto.generator')->updateEntityAlias($node->getTranslation($language), 'insert', ['force' => TRUE]);
      }

      // Save the node.
      $node->save();

      // Save XML Sitemap settings after node is saved.
      if (isset($content['xmlsitemap'])) {
        $translation = $node->getTranslation($language);
        $this->nodeService->saveXmlSitemap($translation, $content['xmlsitemap']);
      }

      return new JsonResponse([
        'message' => $this->t('Node updated successfully'),
        'node_id' => $node->id(),
      ]);
    }
    catch (\Exception $e) {
      \Drupal::logger('vactory_dashboard')->error($e->getMessage());
      return new JsonResponse([
        'message' => $this->t('Error while updating node'),
      ], 400);
    }
  }

  /**
   * Search content for entity queue autocomplete.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response containing search results.
   */
  public function contentSearch(Request $request) {
    $query = $request->query->get('q', '');
    $bundle = $request->query->get('bundle', '');
    $results = [];

    if (strlen($query) >= 2 && !empty($bundle)) {
      // Build the query
      $node_query = $this->entityTypeManager->getStorage('node')->getQuery()
        ->condition('type', $bundle)
        ->condition('title', '%' . \Drupal::database()
            ->escapeLike($query) . '%', 'LIKE')
        ->accessCheck(TRUE)
        ->sort('created', 'DESC')
        ->range(0, 10);

      $nids = $node_query->execute();
      $nodes = $this->entityTypeManager->getStorage('node')
        ->loadMultiple($nids);

      foreach ($nodes as $node) {
        $results[] = [
          'id' => $node->id(),
          'title' => $node->label(),
          'type' => $node->bundle(),
        ];
      }
    }

    return new JsonResponse($results);
  }

  /**
   * Save entity queue items order.
   *
   * @param string $queue_name
   *   The queue machine name.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response indicating success or failure.
   */
  public function saveQueueOrder($queue_name, Request $request) {
    try {
      $content = Json::decode($request->getContent());

      if (!isset($content['items']) || !is_array($content['items'])) {
        throw new \InvalidArgumentException('Invalid request format. Expected items array.');
      }

      // Load the entity subqueue
      $entity_subqueue = $this->entityTypeManager->getStorage('entity_subqueue')
        ->load($queue_name);

      if (!$entity_subqueue) {
        throw new NotFoundHttpException('Queue not found');
      }

      // Update items
      $items = [];
      foreach ($content['items'] as $nid) {
        $items[] = ['target_id' => $nid];
      }

      $entity_subqueue->set('items', $items);
      $entity_subqueue->save();

      return new JsonResponse(['message' => $this->t('Queue order updated successfully')]);
    }
    catch (\Exception $e) {
      return new JsonResponse(
        ['error' => $e->getMessage()],
        500
      );
    }
  }

  /**
   * Returns the URL of a route protected by a CSRF token, with its token.
   *
   * In an HTML request, the URL generator puts a placeholder in place of the
   * token, replaced when the page is rendered. A JSON response is not
   * rendered: the placeholder is replaced here.
   *
   * @param \Drupal\Core\Url $url
   *   The URL.
   *
   * @return string
   *   The URL, with a valid token.
   */
  protected function urlWithCsrfToken(Url $url): string {
    $generated = $url->toString(TRUE);
    $href = $generated->getGeneratedUrl();
    $renderer = \Drupal::service('renderer');
    foreach ($generated->getAttachments()['placeholders'] ?? [] as $placeholder => $build) {
      $href = str_replace($placeholder, (string) $renderer->renderInIsolation($build), $href);
    }
    return $href;
  }

  /**
   * Delete node.
   *
   * The route requires a CSRF token: the delete links of the content listing
   * carry it.
   *
   * @param string $bundle
   *   The node bundle.
   * @param int $nid
   *   The node ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response.
   */
  public function delete($bundle, $nid) {
    try {
      $node = $this->entityTypeManager->getStorage('node')->load($nid);
      if (!$node) {
        throw new NotFoundHttpException('Node not found');
      }
      // The node belongs to the bundle of the route (the route access is
      // checked on that bundle), and the user may delete this node: "delete
      // own" only covers the user's own nodes.
      if ($node->bundle() !== $bundle || !$node->access('delete', $this->currentUser())) {
        throw new \Exception('Access denied');
      }
      $node->delete();
      $url = Url::fromRoute('vactory_dashboard.content_types', ['bundle' => $bundle])
        ->toString();
      return new RedirectResponse($url);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'message' => $this->t('Error while deleting node'),
      ], 400);
    }
  }

  /**
   * Delete multiple nodes.
   *
   * @param string $bundle
   *   The node bundle.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object containing node IDs.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   JSON response indicating success or failure.
   */
  public function deleteNodes($bundle, Request $request) {
    try {
      $content = json_decode($request->getContent(), TRUE);
      $nids = $content['nodeIds'] ?? [];
      if (empty($nids)) {
        throw new \InvalidArgumentException('No node IDs provided for deletion.');
      }
      // Valider nids numériques
      foreach ($nids as $nid) {
        if (!is_numeric($nid)) {
          throw new \InvalidArgumentException('Invalid node ID: ' . $nid);
        }
      }
      $nodes = $this->entityTypeManager->getStorage('node')
        ->loadMultiple($nids);
      if (empty($nodes)) {
        throw new NotFoundHttpException('No nodes found for the provided IDs.');
      }
      // Vérification permissions et bundle
      foreach ($nodes as $node) {
        if ($node->bundle() !== $bundle) {
          throw new \Exception('Node ID ' . $node->id() . ' does not belong to the specified bundle.');
        }
        if (
          !$this->currentUser()->hasPermission("delete any $bundle content") &&
          !($this->currentUser()
              ->hasPermission("delete own $bundle content") && $node->getOwnerId() == $this->currentUser()
              ->id())
        ) {
          throw new \Exception('Access denied for node ID: ' . $node->id());
        }
      }
      foreach ($nodes as $node) {
        $node->delete();
      }
      return new JsonResponse([
        'message' => $this->t('Nodes deleted successfully'),
        'deleted_ids' => $nids,
      ]);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'message' => $this->t('Error while deleting nodes: @error', ['@error' => $e->getMessage()]),
      ], 400);
    }
  }

  /**
   * Export csv model.
   */
  public function exportCsvModel($export_key) {
    try {
      $export = $this->entityTypeManager->getStorage('dynamic_import')
        ->load($export_key);
      if (!$export) {
        throw new NotFoundHttpException('Export not found');
      }
      $config = \Drupal::config('vactory_dynamic_import.dynamic_import.' . $export_key);

      $targetEntity = $config->get('target_entity');
      $targetBundle = $config->get('target_bundle');
      $concernedFields = $config->get('concerned_fields');
      $isTranslation = $config->get('is_translation');
      \Drupal::service('vactory_dynamic_import.helper')->generateCsvModel(
        $targetEntity,
        $targetBundle,
        $concernedFields,
        $isTranslation
      );
      return new JsonResponse(['message' => $this->t('Export started successfully')]);
    }
    catch (\Exception $e) {
      throw new \Exception('Error while exporting');
    }
  }

  /**
   * Handles bulk update of metatag fields for multiple nodes.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request containing JSON payload.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   A JSON response with the update status and count.
   */
  public function editMetatg(Request $request) {
    try {
      $data = json_decode($request->getContent(), TRUE);
      $changes = $data['changes'] ?? [];

      $updated = 0;

      foreach ($changes as $item) {
        $nid = $item['id'] ?? NULL;
        $incomingMetatags = $item['metatags'] ?? [];

        if (!is_scalar($nid) || !ctype_digit((string) $nid) || empty($incomingMetatags) || !is_array($incomingMetatags)) {
          continue;
        }

        // Extract raw values only
        $rawMetatags = [];
        foreach ($incomingMetatags as $key => $info) {
          if (isset($info['raw'])) {
            $rawMetatags[$key] = $info['raw'];
          }
        }

        // The latest revision: the one the edit page shows and saves.
        $node = $this->loadLatestRevision($nid);
        if ($node && $node->access('update') && $node->hasField('field_vactory_meta_tags')) {
          $node->set('field_vactory_meta_tags', [
            'value' => serialize($rawMetatags),
            'format' => 'serialized',
          ]);
          $node->save();
          $updated++;
        }
      }

      return new JsonResponse([
        'status' => 'success',
        'updated' => $updated,
      ], 200);
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'status' => 'error',
        'message' => 'An unexpected error occurred during update.',
      ], 500);
    }
  }

  /**
   * Loads the latest revision of a node.
   *
   * @param int|string $nid
   *   The node ID.
   *
   * @return \Drupal\node\NodeInterface|null
   *   The latest revision, NULL when the node does not exist.
   */
  protected function loadLatestRevision($nid) {
    $storage = $this->entityTypeManager->getStorage('node');
    $vid = $storage->getLatestRevisionId($nid);
    return $vid ? $storage->loadRevision($vid) : NULL;
  }

  /**
   * Returns the list of aliases of published nodes accessible to the user,
   * filtered by an optional search query
   *
   * @param Request $request
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   */
  public function getNodeLinks(Request $request) {
    $query = $request->query->get('q', '');
    $id = $request->query->get('id', '');

    $entityQuery = \Drupal::entityQuery('node')
      ->accessCheck(TRUE)
      ->condition('status', 1);

    if ($id !== '') {
      $entityQuery->condition('nid', (int) $id);
    }
    elseif ($query !== '') {
      $entityQuery->condition('title', '%' . $query . '%', 'LIKE');
    }

    $entityQuery->range(0, 10);

    $nids = $entityQuery->execute();

    $nodes = Node::loadMultiple($nids);
    $links = [];
    $entity_repository = \Drupal::service('entity.repository');
    $current_language = \Drupal::languageManager()
      ->getCurrentLanguage(LanguageInterface::TYPE_URL)
      ->getId();
    foreach ($nodes as $node) {
      $node = $entity_repository->getTranslationFromContext($node, $current_language);
      $url = $node->toUrl()->getInternalPath();
      $links[] = [
        'title' => $node->label(),
        'url' => '/' . $url,
        'type' => $node->bundle(),
        'created' => $node->getCreatedTime(),
        'id' => $node->id(),
        'author' => $node->getOwner()->getDisplayName(),
      ];
    }

    return new JsonResponse($links);
  }

  /**
   * Get referenced taxonomies.
   */
  public function getReferencedTaxonomies($bundle) {
    return new JsonResponse($this->nodeService->getReferencedTaxonomies($bundle));
  }

  /**
   * Formats dashboard social media values for the configured field widget.
   *
   * @param string $bundle
   *   The node bundle.
   * @param string $field_name
   *   The social media field name.
   * @param array $values
   *   Values keyed by platform ID.
   *
   * @return array
   *   Values formatted for the Social Media Links field item.
   */
  protected function prepareSocialMediaLinksFieldValue(string $bundle, string $field_name, array $values): array {
    $form_display = \Drupal::service('entity_display.repository')
      ->getFormDisplay('node', $bundle, 'default');
    $component = $form_display->getComponent($field_name);

    if (($component['type'] ?? '') === 'social_media_links_field_default') {
      $platform_values = [];
      foreach ($values as $platform_id => $value) {
        $platform_values[$platform_id] = ['value' => $value];
      }

      return [['platform_values' => $platform_values]];
    }

    $items = [];
    foreach ($values as $platform_id => $value) {
      if ($value !== '') {
        $items[] = [
          'platform' => $platform_id,
          'value' => $value,
        ];
      }
    }

    return $items;
  }

}
