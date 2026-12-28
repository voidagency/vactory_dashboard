<?php

namespace Drupal\Tests\vactory_dashboard\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dashboard\Traits\DashboardHttpTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * User management pages of the dashboard (Redmine #73563).
 *
 * The webmaster role gets its permissions from the module, as on a site. A
 * user without administrator role only manages accounts that have no
 * permission it does not have and no role placed above its own roles; roles
 * marked as administrator and user 1 are managed by administrators only.
 *
 * The requests go through the HTTP kernel with the session cookie: routing,
 * access checks, then the controller.
 *
 * @group vactory_dashboard
 */
#[RunTestsInSeparateProcesses]
class DashboardUsersAccessTest extends KernelTestBase {

  use UserCreationTrait;
  use DashboardHttpTrait;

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
   * A user with a role that has permissions the webmaster does not have.
   */
  protected UserInterface $superAdmin;

  /**
   * A user with a role placed above the webmaster, without more permissions.
   */
  protected UserInterface $master;

  /**
   * A user with a role placed below, with a permission the webmaster lacks.
   */
  protected UserInterface $auditor;

  /**
   * A user with a role placed below, without more permissions.
   */
  protected UserInterface $editor;

  /**
   * A user without role.
   */
  protected UserInterface $simple;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    // Deleting a user deletes its data and its nodes.
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'filter', 'node']);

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
    $this->superAdmin = $this->createAccount('super', ['super_administrator']);
    $this->master = $this->createAccount('master', ['master']);
    $this->auditor = $this->createAccount('auditor', ['auditor']);
    $this->editor = $this->createAccount('editor', ['editor']);
    $this->simple = $this->createAccount('simple', []);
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
   * The e-mail of a user, as stored.
   */
  protected function storedMail(UserInterface $user): string {
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache([$user->id()]);
    return User::load($user->id())->getEmail();
  }

  /**
   * Accounts the webmaster may not manage.
   */
  protected function protectedAccounts(): array {
    return [
      'administrator role' => $this->admin,
      'role above, with more permissions' => $this->superAdmin,
      'role above, without more permissions' => $this->master,
      'role below, with more permissions' => $this->auditor,
      'user 1' => User::load(1),
    ];
  }

  /**
   * The webmaster cannot open the user form of the core for these accounts.
   */
  public function testCoreEditFormOfPrivilegedAccountsIsDenied(): void {
    $this->logInAs($this->webmaster);
    foreach ($this->protectedAccounts() as $case => $account) {
      $response = $this->send('GET', '/user/' . $account->id() . '/edit');
      $this->assertSame(403, $response->getStatusCode(), $case . ': ' . $this->describe($response));
    }
  }

  /**
   * The webmaster cannot open the dashboard edit page of these accounts.
   */
  public function testDashboardEditOfPrivilegedAccountsIsDenied(): void {
    $this->logInAs($this->webmaster);
    foreach ($this->protectedAccounts() as $case => $account) {
      foreach (['/admin/dashboard/user/%d/edit', '/admin/dashboard/user/%d/edit/data'] as $path) {
        $response = $this->send('GET', sprintf($path, $account->id()));
        $this->assertSame(403, $response->getStatusCode(), $case . ' ' . $path . ': ' . $this->describe($response));
      }
    }
  }

  /**
   * The webmaster cannot change the e-mail of these accounts.
   */
  public function testEmailChangeOfPrivilegedAccountsIsDenied(): void {
    $this->logInAs($this->webmaster);
    $token = $this->token();
    foreach ($this->protectedAccounts() as $case => $account) {
      $before = $this->storedMail($account);
      $response = $this->send('PUT', '/admin/dashboard/settings/user/' . $account->id() . '/edit', ['email' => 'changed@example.org'], $token);
      $this->assertSame(403, $response->getStatusCode(), $case . ': ' . $this->describe($response));
      $this->assertSame($before, $this->storedMail($account), $case);
    }
  }

  /**
   * The webmaster cannot delete these accounts; nothing of the batch is lost.
   */
  public function testDeleteOfPrivilegedAccountsIsDenied(): void {
    $this->logInAs($this->webmaster);
    $token = $this->token();
    foreach ($this->protectedAccounts() as $case => $account) {
      $ids = [$this->simple->id(), $account->id()];
      $response = $this->send('POST', '/admin/dashboard/users/delete', ['userIds' => $ids], $token);
      $this->assertSame(403, $response->getStatusCode(), $case . ': ' . $this->describe($response));
      $this->assertNotNull(User::load($account->id()), $case);
      $this->assertNotNull(User::load($this->simple->id()), $case);
    }
  }

  /**
   * The list leaves out the accounts the webmaster may not manage.
   */
  public function testListLeavesOutPrivilegedAccounts(): void {
    $this->logInAs($this->webmaster);
    $response = $this->send('GET', '/admin/dashboard/users/data?limit=50');
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $ids = array_map('intval', array_column(json_decode($response->getContent(), TRUE)['data'], 'id'));

    $this->assertContains((int) $this->simple->id(), $ids);
    $this->assertContains((int) $this->webmaster->id(), $ids);
    $this->assertContains((int) $this->editor->id(), $ids);
    foreach ($this->protectedAccounts() as $case => $account) {
      $this->assertNotContains((int) $account->id(), $ids, $case);
    }
  }

  /**
   * The webmaster still manages an account without more permissions.
   */
  public function testWebmasterManagesSimpleAccount(): void {
    $this->logInAs($this->webmaster);
    $token = $this->token();

    // A role placed below, without more permissions.
    $path = '/admin/dashboard/settings/user/' . $this->editor->id() . '/edit';
    $response = $this->send('PUT', $path, ['email' => 'editor-new@example.com'], $token);
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('editor-new@example.com', $this->storedMail($this->editor));

    $response = $this->send('GET', '/admin/dashboard/user/' . $this->simple->id() . '/edit/data');
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('simple', json_decode($response->getContent(), TRUE)['user']['name']);

    $response = $this->send('PUT', '/admin/dashboard/settings/user/' . $this->simple->id() . '/edit', [
      'email' => 'simple-new@example.com',
      'status' => 0,
    ], $token);
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('simple-new@example.com', $this->storedMail($this->simple));

    // Roles stay out of reach of a user without administrator role.
    $response = $this->send('PUT', '/admin/dashboard/settings/user/' . $this->simple->id() . '/edit', ['roles' => ['webmaster']], $token);
    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
    $this->assertFalse(User::load($this->simple->id())->hasRole('webmaster'));

    $response = $this->send('POST', '/admin/dashboard/users/delete', ['userIds' => [$this->simple->id()]], $token);
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertNull(User::load($this->simple->id()));
  }

  /**
   * An administrator manages every account and its roles.
   */
  public function testAdministratorManagesPrivilegedAccounts(): void {
    $this->logInAs($this->admin);
    $token = $this->token();

    $response = $this->send('PUT', '/admin/dashboard/settings/user/' . $this->superAdmin->id() . '/edit', [
      'email' => 'super-new@example.com',
      'roles' => ['super_administrator', 'webmaster'],
    ], $token);
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
    $this->assertSame('super-new@example.com', $this->storedMail($this->superAdmin));
    $this->assertTrue(User::load($this->superAdmin->id())->hasRole('webmaster'));

    $response = $this->send('GET', '/admin/dashboard/users/data?limit=50');
    $ids = array_map('intval', array_column(json_decode($response->getContent(), TRUE)['data'], 'id'));
    $this->assertContains((int) $this->superAdmin->id(), $ids);
  }

  /**
   * The routes stay open to "administer users", without the new permission.
   */
  public function testAdministerUsersStillOpensThePages(): void {
    $this->logIn(['access dashboard', 'administer users']);
    $response = $this->send('GET', '/admin/dashboard/user/' . $this->simple->id() . '/edit/data');
    $this->assertSame(200, $response->getStatusCode(), $this->describe($response));
  }

  /**
   * A user without one of the two permissions gets a 403.
   */
  public function testWithoutPermissionIsDenied(): void {
    $this->logIn(['access dashboard']);
    $response = $this->send('GET', '/admin/dashboard/user/' . $this->simple->id() . '/edit/data');
    $this->assertSame(403, $response->getStatusCode(), $this->describe($response));
  }

}
