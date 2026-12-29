<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\Traits\DashboardHttpTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;

/**
 * Account creation from the dashboard (Redmine #73588).
 *
 * A user without administrator role only gives the roles it may manage, as for
 * the other user pages (Redmine #73563): no administrator role, no role placed
 * above its own roles, no role with a permission it does not have. The check
 * is made on the server, whatever the request sends.
 *
 * The requests go through the HTTP kernel with the session cookie: routing,
 * access checks (permission and X-CSRF-Token header), then the controller.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class DashboardUsersCreateTest extends KernelTestBase {

  use AssertMailTrait;
  use UserCreationTrait;
  use DashboardHttpTrait;

  /**
   * The page of the form.
   */
  protected const PAGE = '/admin/dashboard/users/add';

  /**
   * The route that creates the account.
   */
  protected const CREATE = '/admin/dashboard/users/create';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'path_alias',
    'language',
    'locale',
    'token',
    'metatag',
    'twig_tweak',
    'vactory_dashboard',
  ];

  /**
   * The webmaster who acts.
   */
  protected UserInterface $webmaster;

  /**
   * A user with an administrator role.
   */
  protected UserInterface $admin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'filter', 'node']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();

    // User 1.
    $this->createUser([], 'root');

    // Roles in the order of the profile: the lower the weight, the higher the
    // role.
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'weight' => 2, 'is_admin' => TRUE])->save();
    Role::create(['id' => 'super_administrator', 'label' => 'Super administrator', 'weight' => 3])
      ->grantPermission('access dashboard')
      ->grantPermission('administer users')
      ->grantPermission('administer permissions')
      ->save();
    Role::create(['id' => 'master', 'label' => 'Master', 'weight' => 4])
      ->grantPermission('access dashboard')
      ->save();
    Role::create(['id' => 'webmaster', 'label' => 'Webmaster', 'weight' => 5])->save();
    $this->container->get('module_handler')->loadInclude('vactory_dashboard', 'install');
    _assign_permissions_to_webmaster();
    Role::create(['id' => 'editor', 'label' => 'Editor', 'weight' => 6])
      ->grantPermission('access dashboard')
      ->save();
    Role::create(['id' => 'auditor', 'label' => 'Auditor', 'weight' => 7])
      ->grantPermission('administer permissions')
      ->save();

    $this->webmaster = $this->createAccount('webmaster', ['webmaster']);
    $this->admin = $this->createAccount('admin', ['administrator']);
  }

  /**
   * Creates an active user with the given roles.
   */
  protected function createAccount(string $name, array $roles): UserInterface {
    $user = User::create([
      'name' => $name,
      'mail' => $name . '@example.com',
      'pass' => 'initial-' . $name,
      'status' => 1,
      'roles' => $roles,
    ]);
    $user->save();
    return $user;
  }

  /**
   * Logs the given account in: the session holds its id.
   */
  protected function logInAs(AccountInterface $account): void {
    $this->setCurrentUser($account);
    $this->session()->set('uid', $account->id());
  }

  /**
   * Loads a user by name, from the storage.
   */
  protected function loadByName(string $name): ?UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $users = $storage->loadByProperties(['name' => $name]);
    return $users ? reset($users) : NULL;
  }

  /**
   * The body of a creation request.
   */
  protected function account(string $name, array $roles = [], array $extra = []): array {
    return $extra + [
      'name' => $name,
      'email' => $name . '@example.org',
      'password' => 'A-long-password-' . $name,
      'roles' => $roles,
      'status' => TRUE,
    ];
  }

  /**
   * The role IDs offered by the form, from its settings.
   */
  protected function offeredRoles(Response $response): array {
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertMatchesRegularExpression('@"createPath":"[^"]*\\\\/admin\\\\/dashboard\\\\/users\\\\/create"@', (string) $response->getContent());
    preg_match('@data-roles="([^"]*)"@', (string) $response->getContent(), $match);
    $this->assertNotEmpty($match, 'The form gives its roles.');
    return array_keys(json_decode(html_entity_decode($match[1], ENT_QUOTES), TRUE));
  }

  /**
   * The webmaster creates an account with a role it may give.
   */
  public function testWebmasterCreatesAccountWithAllowedRole(): void {
    $this->logInAs($this->webmaster);

    $roles = $this->offeredRoles($this->send('GET', self::PAGE));
    sort($roles);
    $this->assertSame(['editor', 'webmaster'], $roles);

    $response = $this->send('POST', self::CREATE, $this->account('newcomer', ['editor']), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $this->assertStringNotContainsString('A-long-password', (string) $response->getContent());

    $user = $this->loadByName('newcomer');
    $this->assertNotNull($user);
    $this->assertSame((int) $user->id(), json_decode($response->getContent(), TRUE)['id']);
    $this->assertSame('newcomer@example.org', $user->getEmail());
    $this->assertSame(['authenticated', 'editor'], $user->getRoles());
    $this->assertTrue($user->isActive());
    $this->assertTrue($this->container->get('password')->check('A-long-password-newcomer', $user->getPassword()));
    // A password was given and no notification asked: no mail.
    $this->assertCount(0, $this->getMails());

    // An account without role.
    $response = $this->send('POST', self::CREATE, $this->account('plain', [], ['status' => FALSE]), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(['authenticated'], $this->loadByName('plain')->getRoles());
    $this->assertFalse($this->loadByName('plain')->isActive());
  }

  /**
   * The list of the users links to the form, with either permission.
   */
  public function testListLinksToTheForm(): void {
    $this->logInAs($this->webmaster);
    $response = $this->send('GET', '/admin/dashboard/users');
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertStringContainsString('href="' . self::PAGE . '"', (string) $response->getContent());

    $this->logIn(['access dashboard', 'administer users']);
    $response = $this->send('GET', '/admin/dashboard/users');
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertStringContainsString('href="' . self::PAGE . '"', (string) $response->getContent());
  }

  /**
   * The webmaster cannot give a role it may not manage; nothing is created.
   */
  public function testWebmasterCannotGiveProtectedRole(): void {
    $this->logInAs($this->webmaster);
    $token = $this->token();
    $cases = [
      'administrator role' => 'administrator',
      'role above, with more permissions' => 'super_administrator',
      'role above, without more permissions' => 'master',
      'role below, with more permissions' => 'auditor',
    ];
    foreach ($cases as $case => $role) {
      $name = 'try_' . $role;
      $response = $this->send('POST', self::CREATE, $this->account($name, ['editor', $role]), $token);
      $this->assertSame(403, $response->getStatusCode(), $case . ': ' . $this->describe($response));
      $this->assertNull($this->loadByName($name), $case);
    }

    // A role that does not exist.
    $response = $this->send('POST', self::CREATE, $this->account('try_unknown', ['unknown']), $token);
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->loadByName('try_unknown'));

    // The authenticated role is not a role to give.
    $response = $this->send('POST', self::CREATE, $this->account('try_authenticated', ['authenticated']), $token);
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->loadByName('try_authenticated'));
  }

  /**
   * An administrator offers and gives every role.
   */
  public function testAdministratorGivesAnyRole(): void {
    $this->logInAs($this->admin);

    $roles = $this->offeredRoles($this->send('GET', self::PAGE));
    sort($roles);
    $this->assertSame(['administrator', 'auditor', 'editor', 'master', 'super_administrator', 'webmaster'], $roles);

    $response = $this->send('POST', self::CREATE, $this->account('chief', ['administrator', 'super_administrator']), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $this->assertSame(['authenticated', 'administrator', 'super_administrator'], $this->loadByName('chief')->getRoles());
  }

  /**
   * Name, e-mail and password are checked; nothing is created on error.
   */
  public function testValidation(): void {
    $this->logInAs($this->webmaster);
    $token = $this->token();
    $cases = [
      'name taken' => [$this->account('webmaster'), 'name'],
      'name taken, other case' => [$this->account('WebMaster'), 'name'],
      'name too short' => [$this->account('abc'), 'name'],
      'name with a forbidden character' => [$this->account('bad<name>'), 'name'],
      'e-mail taken' => [$this->account('other', [], ['email' => 'webmaster@example.com']), 'email'],
      'e-mail invalid' => [$this->account('other', [], ['email' => 'not-an-email']), 'email'],
      'e-mail missing' => [$this->account('other', [], ['email' => '']), 'email'],
      'password too short' => [$this->account('other', [], ['password' => 'short']), 'password'],
    ];
    foreach ($cases as $case => [$body, $field]) {
      $response = $this->send('POST', self::CREATE, $body, $token);
      $this->assertSame(400, $response->getStatusCode(), $case . ': ' . $this->describe($response));
      $this->assertArrayHasKey($field, json_decode($response->getContent(), TRUE)['errors'] ?? [], $case);
    }
    $this->assertNull($this->loadByName('other'));
    $this->assertNull($this->loadByName('abc'));

    $response = $this->send('POST', self::CREATE, NULL, $token);
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * The required text fields of the accounts are asked and checked.
   */
  public function testRequiredTextFieldsOfTheSite(): void {
    FieldStorageConfig::create([
      'field_name' => 'field_first_name',
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_first_name',
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'First name',
      'required' => TRUE,
    ])->save();
    $this->logInAs($this->webmaster);

    $response = $this->send('GET', self::PAGE);
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    preg_match('@data-fields="([^"]*)"@', (string) $response->getContent(), $match);
    $this->assertSame(['field_first_name' => 'First name'], json_decode(html_entity_decode($match[1] ?? '', ENT_QUOTES), TRUE));

    $response = $this->send('POST', self::CREATE, $this->account('nofirst', [], ['fields' => ['field_first_name' => ' ']]), $this->token());
    $this->assertSame(400, $response->getStatusCode(), $this->describe($response));
    $this->assertArrayHasKey('field_first_name', json_decode($response->getContent(), TRUE)['errors']);
    $this->assertNull($this->loadByName('nofirst'));

    $response = $this->send('POST', self::CREATE, $this->account('withfirst', [], ['fields' => ['field_first_name' => 'Ada']]), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('Ada', $this->loadByName('withfirst')->get('field_first_name')->value);
  }

  /**
   * Without password, the account gets the mail of the core with its link.
   */
  public function testWithoutPasswordSendsTheLoginLink(): void {
    $this->logInAs($this->webmaster);

    $response = $this->send('POST', self::CREATE, $this->account('linked', [], ['password' => '']), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $user = $this->loadByName('linked');
    $this->assertNotNull($user);
    $this->assertNotEmpty($user->getPassword(), 'A random password is stored.');

    $mails = $this->getMails(['id' => 'user_register_admin_created']);
    $this->assertCount(1, $mails);
    $this->assertSame('linked@example.org', $mails[0]['to']);
    $this->assertStringContainsString('/user/reset/' . $user->id() . '/', $mails[0]['body']);

    // With a password, the mail is sent when asked.
    $response = $this->send('POST', self::CREATE, $this->account('notified', [], ['notify' => TRUE]), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $this->assertCount(2, $this->getMails(['id' => 'user_register_admin_created']));
  }

  /**
   * A mail that cannot be sent is reported; no account without a way in.
   */
  public function testMailThatCannotBeSent(): void {
    $mail_manager = $this->createMock(MailManagerInterface::class);
    $mail_manager->method('mail')->willReturn(['result' => FALSE]);
    $this->container->set('plugin.manager.mail', $mail_manager);
    $this->logInAs($this->webmaster);

    // Without password, the account would have no way in: it is not created.
    $response = $this->send('POST', self::CREATE, $this->account('unreachable', [], ['password' => '']), $this->token());
    $this->assertSame(500, $response->getStatusCode(), $this->describe($response));
    $this->assertStringContainsString("n'a pas été créé", json_decode($response->getContent(), TRUE)['errors']['form']);
    $this->assertNull($this->loadByName('unreachable'));

    // The name is free again: the creation with a password works.
    $response = $this->send('POST', self::CREATE, $this->account('unreachable', [], ['notify' => TRUE]), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
    $body = json_decode($response->getContent(), TRUE);
    $this->assertFalse($body['mail_sent']);
    $this->assertNotEmpty($body['warning']);
    $this->assertNotNull($this->loadByName('unreachable'));
  }

  /**
   * The creation requires the CSRF token of the session and a POST.
   */
  public function testCreationRequiresTokenAndPost(): void {
    $this->logInAs($this->webmaster);

    $response = $this->send('POST', self::CREATE, $this->account('notoken'));
    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $response = $this->send('POST', self::CREATE, $this->account('badtoken'), 'not-the-token');
    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $response = $this->send('PUT', self::CREATE, $this->account('put'), $this->token());
    $this->assertSame(405, $response->getStatusCode(), $this->describe($response));

    $this->assertNull($this->loadByName('notoken'));
    $this->assertNull($this->loadByName('badtoken'));
    $this->assertNull($this->loadByName('put'));
  }

  /**
   * The routes stay open to "administer users", without the new permission.
   */
  public function testAdministerUsersOpensTheRoutes(): void {
    $this->logIn(['access dashboard', 'administer users']);
    $this->assertSame(200, $this->send('GET', self::PAGE)->getStatusCode());
    $response = $this->send('POST', self::CREATE, $this->account('byadminister'), $this->token());
    $this->assertSame(201, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * A user without one of the two permissions gets a 403.
   */
  public function testWithoutPermissionIsDenied(): void {
    $this->logIn(['access dashboard']);
    $this->assertSame(403, $this->send('GET', self::PAGE)->getStatusCode());
    $response = $this->send('POST', self::CREATE, $this->account('denied'), $this->token());
    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->loadByName('denied'));
  }

  /**
   * An anonymous user gets a 403.
   */
  public function testAnonymousIsDenied(): void {
    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertSame(403, $this->send('GET', self::PAGE)->getStatusCode());
    $response = $this->send('POST', self::CREATE, $this->account('anonymous'), $this->token());
    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertNull($this->loadByName('anonymous'));
  }

}
