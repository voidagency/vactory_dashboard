<?php

namespace Drupal\vactory_dashboard\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\vactory_dashboard\ConfigFileUsage;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Regroupement de la configuration generale de la Dashboard.
 */
class VactoryDashboardSettingsForm extends ConfigFormBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Constructs a VactoryDashboardSettingsForm object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(ConfigFactoryInterface $config_factory, TypedConfigManagerInterface $typed_config_manager, EntityTypeManagerInterface $entityTypeManager) {
    parent::__construct($config_factory, $typed_config_manager);
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('entity_type.manager')
    );
  }

  public function getFormId() {
    return 'vactory_dashboard_settings_form';
  }

  protected function getEditableConfigNames() {
    return [
      'vactory_dashboard.global.settings',
    ];
  }

  public function buildForm(array $form, FormStateInterface $form_state) {
    $form = parent::buildForm($form, $form_state);
    $config = $this->config('vactory_dashboard.global.settings');

    $form['redirect'] = [
      '#type' => 'details',
      '#title' => $this->t('Redirect to dashboard'),
      '#open' => TRUE,
    ];

    $form['redirect']['dashboard'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Redirect to vactory dashboard after login'),
      '#default_value' => $config->get('dashboard') ?? true,
    ];

    $form['pagespeed'] = [
      '#type' => 'details',
      '#title' => $this->t('Page speed button'),
      '#open' => TRUE,
    ];

    $form['pagespeed']['pagespeed_btn'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show/hide page speed button'),
      '#default_value' => $config->get('pagespeed_btn') ?? true,
    ];

    $form['clear_cache'] = [
      '#type' => 'details',
      '#title' => $this->t('Clear cache button'),
      '#open' => TRUE,
    ];

    $form['clear_cache']['clear_cache_btn'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show clear cache button'),
      '#default_value' => $config->get('clear_cache_btn') ?? true,
    ];

    $form['image'] = [
      '#type' => 'managed_file',
      '#title' => $this->t('Logo'),
      '#default_value' => $config->get('image') ?? "",
      '#upload_location' => 'public://logos/',
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg jpeg webp'],
        'FileSizeLimit' => ['fileLimit' => 5242880],
      ],
      '#description' => $this->t('Upload an image (jpg, jpeg, png, webp).'),
    ];

    // --- SECTION MENU --- //
    $menu_config = $this->config('vactory_dashboard.global.settings');
    $menu_storage = $this->entityTypeManager->getStorage('menu');
    $menus = $menu_storage->loadMultiple();

    $menu_options = [];
    foreach ($menus as $menu) {
      $menu_options[$menu->id()] = $menu->label() . ' (' . $menu->id() . ')';
    }

    $form['menu_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Menu Settings'),
      '#open' => TRUE,
    ];
    $form['menu_settings']['menu_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Select Menu'),
      '#options' => $menu_options,
      '#default_value' => $menu_config->get('menu_id') ?? 'main',
      '#required' => TRUE,
      '#description' => $this->t('Select the menu machine name you want to use.'),

    ];

    // SECTION LANGUAGES //
    $form['language'] = [
      '#type' => 'details',
      '#title' => $this->t('Languages to display in dashboard'),
      '#open' => TRUE,
    ];

    // Get all available languages
    $languages = \Drupal::languageManager()->getLanguages();
    $language_options = [];
    foreach ($languages as $language) {
      $language_options[$language->getId()] = $language->getName();
    }

    // Get the site default language (the one marked as default in language config).
    $default_langcode = \Drupal::languageManager()->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();

    // Get current config.
    $selected_languages = $config->get('dashboard_languages') ?? [];

    // Ensure default language is always selected.
    if (empty($selected_languages)) {
      $selected_languages = [$default_langcode => $default_langcode];
    }
    else {
      $selected_languages[$default_langcode] = $default_langcode;
    }

    // Languages checkboxes
    $form['language']['dashboard_languages'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Languages'),
      '#description' => $this->t('Select the languages you want to display in the dashboard.'),
      '#options' => $language_options,
      '#default_value' => $selected_languages,
    ];

    // Disable the default language checkbox
    $form['language']['dashboard_languages'][$default_langcode] = [
      '#disabled' => TRUE,
      '#description' => $this->t('Default language - cannot be disabled'),
    ];

    $display_options = [
      'select' => $this->t('Select'),
      'list' => $this->t('List'),
    ];
    
    $default_display = $config->get('display_format') ?? 'list';
    $form['language']['display_format'] = [
      '#type' => 'select',
      '#title' => $this->t('Display format'),
      '#description' => $this->t('Choose whether languages appear as a dropdown or a list'),
      '#options' => $display_options,
      '#default_value' => $default_display,
    ];

    // SECTION WEBFORMS //
    $form['webforms'] = [
      '#type' => 'details',
      '#title' => $this->t('Webforms to display in dashboard'),
      '#open' => TRUE,
    ];

    // Charger tous les webforms existants
    $webforms = \Drupal::entityTypeManager()
      ->getStorage('webform')
      ->loadMultiple();

    $options = [];
    foreach ($webforms as $webform) {
      $options[$webform->id()] = $webform->label();
    }

    // Lire la config existante
    $selected_webforms = $config->get('dashboard_webforms') ?? [];

    // Checkbox group
    $form['webforms']['dashboard_webforms'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Webforms to display in dashboard'),
      '#description' => $this->t('Select the webforms you want to display in the dashboard.'),
      '#options' => $options,
      '#default_value' => $selected_webforms,
    ];

    // Content types
    $form['content_types'] = [
      '#type' => 'details',
      '#title' => $this->t('Content types to display on dashboard sidebar'),
      '#open' => TRUE,
    ];

    $content_types = \Drupal::entityTypeManager()
      ->getStorage('node_type')
      ->loadMultiple();

    $options = [];
    foreach ($content_types as $content_type) {
      $options[$content_type->id()] = $content_type->label();
    }

    $config = $this->config('vactory_dashboard.global.settings');
    $selected_content_types = $config->get('dashboard_content_types') ?? [];

    $form['content_types']['dashboard_content_types'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Content types'),
      '#description' => $this->t('Select the content types you want to display on the dashboard sidebar.'),
      '#options' => $options,
      '#default_value' => $selected_content_types,
    ];

    // Taxonomies
    $form['taxonomies'] = [
      '#type' => 'details',
      '#title' => $this->t('Taxonomies to display on dashboard sidebar'),
      '#open' => TRUE,
    ];

    $taxonomies = \Drupal::entityTypeManager()
      ->getStorage('taxonomy_vocabulary')
      ->loadMultiple();

    $options = [];
    foreach ($taxonomies as $taxonomy) {
      $options[$taxonomy->id()] = $taxonomy->label();
    }

    $config = $this->config('vactory_dashboard.global.settings');
    $selected_taxonomies = $config->get('dashboard_taxonomies') ?? [];

    $form['taxonomies']['dashboard_taxonomies'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Taxonomies'),
      '#description' => $this->t('Select the taxonomies you want to display on the dashboard sidebar.'),
      '#options' => $options,
      '#default_value' => $selected_taxonomies,
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    parent::submitForm($form, $form_state);

    // Sauvegarde menu
    $menu_id = $form_state->getValue('menu_id');
    $this->config('vactory_dashboard.global.settings')
      ->set('menu_id', $menu_id)
      ->save();

    // Save languages configuration
    $selected_languages = array_filter($form_state->getValue('dashboard_languages'));
    $languages_display_format = $form_state->getValue('display_format');
    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('dashboard_languages', $selected_languages)
      ->set('display_format', $languages_display_format)
      ->save();

    $selected_webforms = array_filter($form_state->getValue('dashboard_webforms'));
    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('dashboard_webforms', $selected_webforms)
      ->save();

    $selected_content_types = array_filter($form_state->getValue('dashboard_content_types'));
    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('dashboard_content_types', $selected_content_types)
      ->save();

    $selected_taxonomies = array_filter($form_state->getValue('dashboard_taxonomies'));
    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('dashboard_taxonomies', $selected_taxonomies)
      ->save();

    $config = $this->configFactory()->getEditable('vactory_dashboard.global.settings');
    $old_image = $config->get('image');
    $config->set('image', $form_state->getValue('image') ?? [])->save();
    ConfigFileUsage::sync('vactory_dashboard.global.settings', $old_image, $config->get('image'));

    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('dashboard', $form_state->getValue('dashboard') ?? "")
      ->save();

    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('pagespeed_btn', $form_state->getValue('pagespeed_btn') ?? false)
      ->save();

    $this->configFactory()->getEditable('vactory_dashboard.global.settings')
      ->set('clear_cache_btn', $form_state->getValue('clear_cache_btn') ?? false)
      ->save();

    \Drupal::cache()->delete('vactory_dashboard.vocabularies');
    \Drupal::cache()->delete('vactory_dashboard.content_types_items');
    \Drupal::cache()->delete('vactory_dashboard.forms');
    \Drupal::cache()->delete('vactory_dashboard.principal_menu_items');

    $this->messenger()
      ->addStatus($this->t('Dashboard settings saved successfully.'));
  }

}
