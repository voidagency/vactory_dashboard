<?php

namespace Drupal\vactory_dashboard\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Closes the JSON:API route of the search index of the dashboard.
 *
 * The jsonapi_search_api module gives a public route to every search index.
 * This one is internal: the dashboard reads it in PHP, never by this route.
 */
class SearchIndexRouteSubscriber extends RouteSubscriberBase {

  /**
   * Route of the search index of the dashboard.
   */
  protected const INDEX_ROUTE = 'jsonapi_search_api.index_vactory_dashboard_search';

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    $collection->get(self::INDEX_ROUTE)?->setRequirement('_access', 'FALSE');
  }

}
