<?php

namespace Drupal\Tests\vactory_dashboard\Traits;

use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends requests through the HTTP kernel of a Kernel test, as a logged user.
 *
 * Needs \Drupal\Tests\user\Traits\UserCreationTrait.
 */
trait DashboardHttpTrait {

  /**
   * Logs a new user in: the session holds its id, as after a login.
   *
   * @param string[] $permissions
   *   The permissions of the user.
   *
   * @return \Drupal\Core\Session\AccountInterface
   *   The user.
   */
  protected function logIn(array $permissions): AccountInterface {
    $account = $this->createUser($permissions);
    $this->setCurrentUser($account);
    $this->session()->set('uid', $account->id());
    return $account;
  }

  /**
   * Returns the CSRF token of the session, from /session/token.
   */
  protected function token(): string {
    $response = $this->send('GET', '/session/token');
    $this->assertSame(200, $response->getStatusCode());
    return (string) $response->getContent();
  }

  /**
   * Returns the started session of the test.
   */
  protected function session() {
    $session = $this->container->get('request_stack')->getSession();
    if (!$session->isStarted()) {
      $session->start();
    }
    return $session;
  }

  /**
   * Sends a request through the HTTP kernel, with the session cookie.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $uri
   *   The path, with its query.
   * @param array|null $body
   *   The JSON body, if any.
   * @param string|null $token
   *   The X-CSRF-Token header, if any.
   * @param \Symfony\Component\HttpFoundation\File\UploadedFile|null $file
   *   The uploaded file, sent as "file", if any.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  protected function send(string $method, string $uri, ?array $body = NULL, ?string $token = NULL, ?UploadedFile $file = NULL): Response {
    $files = $file ? ['file' => $file] : [];
    $request = Request::create($uri, $method, [], [], $files, [], $body === NULL ? NULL : json_encode($body));
    if ($body !== NULL) {
      $request->headers->set('Content-Type', 'application/json');
    }
    if ($token !== NULL) {
      $request->headers->set('X-CSRF-Token', $token);
    }
    $session = $this->session();
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, $session->getId());
    $request->setSession($session);
    // The error page of a previous request gives the router a request context
    // in GET: give it back the context of the container.
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Describes a response for an assertion message: its title or its body.
   */
  protected function describe(Response $response): string {
    $content = (string) $response->getContent();
    return $response->getStatusCode() . ' ' . (preg_match('@<title>(.*?)</title>@s', $content, $match) ? $match[1] : substr($content, 0, 500));
  }

}
