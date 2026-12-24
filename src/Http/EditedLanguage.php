<?php

namespace Drupal\vactory_dashboard\Http;

use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * The language a dashboard request edits.
 *
 * Shared by the access check of the node routes and their controllers, so
 * that the language checked is the language saved.
 */
final class EditedLanguage {

  /**
   * Returns the language edited by a request.
   *
   * The "language" of the JSON body, whatever the content type of the
   * request; else the language of the URL.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Drupal\Core\Language\LanguageManagerInterface $language_manager
   *   The language manager.
   *
   * @return string
   *   The language code.
   */
  public static function fromRequest(Request $request, LanguageManagerInterface $language_manager): string {
    $content = json_decode((string) $request->getContent(), TRUE);
    if (is_array($content) && !empty($content['language']) && is_string($content['language'])) {
      return $content['language'];
    }
    return $language_manager->getCurrentLanguage(LanguageInterface::TYPE_URL)->getId();
  }

}
