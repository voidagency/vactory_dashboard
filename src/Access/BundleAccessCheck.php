<?php

namespace Drupal\vactory_dashboard\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Access to the node routes of a content type of the dashboard.
 *
 * The route option "_vactory_dashboard_node_operation" names the node
 * operation the route needs:
 * - "update": the node {nid} is of the type {bundle} and the user may update
 *   its latest revision (the one the dashboard edits), in the language of the
 *   request when the node has that translation;
 * - "create": the user may create a node of the type {bundle}.
 * Without the option, one of the permissions of the type is enough: the
 * controller checks each node.
 */
class BundleAccessCheck implements AccessInterface, ContainerInjectionInterface {

  /**
   * The permissions on a content type, %s being the type.
   */
  protected const BUNDLE_PERMISSIONS = [
    'create %s content',
    'edit own %s content',
    'edit any %s content',
    'delete own %s content',
    'delete any %s content',
    'view %s revisions',
    'revert %s revisions',
    'delete %s revisions',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected LanguageManagerInterface $languageManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('language_manager'),
    );
  }

  /**
   * Checks the access to a node route of a content type.
   *
   * @param string $bundle
   *   The content type (bundle).
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The current user.
   * @param \Symfony\Component\Routing\Route|null $route
   *   The route.
   * @param \Drupal\Core\Routing\RouteMatchInterface|null $route_match
   *   The route match, for the node {nid}.
   * @param \Symfony\Component\HttpFoundation\Request|null $request
   *   The request, for the language edited.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function access($bundle, AccountInterface $account, ?Route $route = NULL, ?RouteMatchInterface $route_match = NULL, ?Request $request = NULL): AccessResultInterface {
    $operation = $route?->getOption('_vactory_dashboard_node_operation');
    if ($operation === 'create') {
      return $this->entityTypeManager->getAccessControlHandler('node')
        ->createAccess($bundle, $account, [], TRUE);
    }
    if ($operation === 'update') {
      return $this->nodeAccess((string) $bundle, $route_match?->getRawParameter('nid'), $account, $request);
    }
    return $this->bundleAccess((string) $bundle, $account);
  }

  /**
   * The update access to the node {nid}, of the type {bundle}.
   *
   * A node that does not exist is left to the controller (not found), with
   * the access of the type.
   */
  protected function nodeAccess(string $bundle, $nid, AccountInterface $account, ?Request $request): AccessResultInterface {
    $node = is_numeric($nid) ? $this->loadLatestRevision($nid) : NULL;
    if (!$node) {
      return $this->bundleAccess($bundle, $account);
    }
    if ($node->bundle() !== $bundle) {
      return AccessResult::forbidden('The node is not of the type of the route.')->addCacheableDependency($node);
    }
    $langcode = $this->editedLanguage($request);
    if ($node->hasTranslation($langcode)) {
      $node = $node->getTranslation($langcode);
    }
    return $node->access('update', $account, TRUE);
  }

  /**
   * Loads the latest revision of a node.
   */
  protected function loadLatestRevision($nid): ?NodeInterface {
    $storage = $this->entityTypeManager->getStorage('node');
    $vid = $storage->getLatestRevisionId($nid);
    return $vid ? $storage->loadRevision($vid) : NULL;
  }

  /**
   * The language edited: "language" of a JSON body, else of the URL.
   *
   * As the controllers of the dashboard read it.
   */
  protected function editedLanguage(?Request $request): string {
    if ($request && $request->isMethod('POST') && str_contains((string) $request->headers->get('Content-Type'), 'json')) {
      $content = json_decode((string) $request->getContent(), TRUE);
      if (is_array($content) && !empty($content['language']) && is_string($content['language'])) {
        return $content['language'];
      }
    }
    return $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();
  }

  /**
   * One of the permissions of the content type.
   */
  protected function bundleAccess(string $bundle, AccountInterface $account): AccessResultInterface {
    foreach (static::BUNDLE_PERMISSIONS as $permission) {
      if ($account->hasPermission(sprintf($permission, $bundle))) {
        return AccessResult::allowed()->cachePerPermissions();
      }
    }
    return AccessResult::forbidden()->cachePerPermissions();
  }

}
