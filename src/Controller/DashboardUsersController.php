<?php

namespace Drupal\vactory_dashboard\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;
use Drupal\user\UserInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Validation;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Controller for the users dashboard.
 */
class DashboardUsersController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The password generator.
   *
   * @var \Drupal\Core\Password\PasswordGeneratorInterface
   */
  protected $passwordGenerator;

  /**
   * Role IDs the current user may not manage, once computed.
   *
   * @var string[]|null
   */
  protected $protectedRoleIds;

  /**
   * Constructs a new DashboardUsersController object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountProxyInterface $current_user
   *   The current user.
   * @param \Drupal\Core\Password\PasswordGeneratorInterface $password_generator
   *   The password generator.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entity_field_manager
   *   The entity field manager.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, AccountProxyInterface $current_user, PasswordGeneratorInterface $password_generator, EntityFieldManagerInterface $entity_field_manager) {
    $this->entityTypeManager = $entity_type_manager;
    $this->currentUser = $current_user;
    $this->passwordGenerator = $password_generator;
    $this->entityFieldManager = $entity_field_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('current_user'),
      $container->get('password_generator'),
      $container->get('entity_field.manager')
    );
  }

  /**
   * Checks if the current user is user 1 or has an administrator role.
   *
   * An administrator role is a role marked as such ("is_admin"): it has all
   * the permissions.
   *
   * @return bool
   *   TRUE if the user is an admin, FALSE otherwise.
   */
  protected function isCurrentUserAdmin() {
    if ((int) $this->currentUser->id() === 1) {
      return TRUE;
    }
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple($this->currentUser->getRoles(TRUE));
    foreach ($roles as $role) {
      if ($role->isAdmin()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the roles the current user may not manage.
   *
   * A role is protected when it is an administrator role, when it has a
   * permission the current user does not have, or when it comes before every
   * role of the current user in the order of the roles (lower weight: a role
   * placed above). An administrator manages all the roles.
   *
   * @return string[]
   *   The protected role IDs.
   */
  protected function getProtectedRoleIds() {
    if (isset($this->protectedRoleIds)) {
      return $this->protectedRoleIds;
    }
    $this->protectedRoleIds = [];
    if ($this->isCurrentUserAdmin()) {
      return $this->protectedRoleIds;
    }
    $storage = $this->entityTypeManager->getStorage('user_role');
    $own = [];
    $own_weights = [];
    foreach ($storage->loadMultiple($this->currentUser->getRoles()) as $role_id => $role) {
      $own = array_merge($own, $role->getPermissions());
      if ($role_id !== RoleInterface::AUTHENTICATED_ID) {
        $own_weights[] = $role->getWeight();
      }
    }
    $own_rank = $own_weights ? min($own_weights) : PHP_INT_MAX;
    foreach ($storage->loadMultiple() as $role_id => $role) {
      if ($role_id === RoleInterface::ANONYMOUS_ID || $role_id === RoleInterface::AUTHENTICATED_ID) {
        continue;
      }
      if ($role->isAdmin() || $role->getWeight() < $own_rank || array_diff($role->getPermissions(), $own)) {
        $this->protectedRoleIds[] = $role_id;
      }
    }
    return $this->protectedRoleIds;
  }

  /**
   * Checks if the current user may view, edit or delete the given user.
   *
   * None of the roles of the target user is protected (see
   * ::getProtectedRoleIds()). User 1 is managed by an admin only.
   *
   * @param \Drupal\user\UserInterface $user
   *   The target user.
   *
   * @return bool
   *   TRUE if the current user may manage the target user.
   */
  protected function canManageUser(UserInterface $user) {
    if ($this->isCurrentUserAdmin()) {
      return TRUE;
    }
    if ((int) $user->id() === 1) {
      return FALSE;
    }
    return !array_intersect($user->getRoles(TRUE), $this->getProtectedRoleIds());
  }

  /**
   * Returns the roles the current user may give to an account.
   *
   * Every role but anonymous and authenticated, less the protected roles (see
   * ::getProtectedRoleIds()): an administrator gives every role.
   *
   * @return string[]
   *   The role labels, keyed by role ID, in the order of the roles.
   */
  protected function getAssignableRoles() {
    $options = [];
    $protected = $this->getProtectedRoleIds();
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role_id => $role) {
      if ($role_id === RoleInterface::ANONYMOUS_ID || $role_id === RoleInterface::AUTHENTICATED_ID || in_array($role_id, $protected, TRUE)) {
        continue;
      }
      $options[$role_id] = $role->label();
    }
    return $options;
  }

  /**
   * Returns the users dashboard page.
   *
   * @return array
   *   A render array for the users dashboard.
   */
  public function content() {
    $roles = Role::loadMultiple();
    $role_options = [];
    foreach ($roles as $role_id => $role) {
      if ($role_id !== 'anonymous' && $role_id !== 'authenticated') {
        $role_options[$role_id] = $role->label();
      }
    }

    return [
      '#theme' => 'vactory_dashboard_users',
      '#title' => $this->t('Users'),
      '#attached' => [
        'library' => ['vactory_dashboard/alpine-users-list'],
        'drupalSettings' => [
          'vactoryDashboard' => [
            'deletePath' => Url::fromRoute('vactory_dashboard.users.delete')
              ->toString(),
            'dataPath' => Url::fromRoute('vactory_dashboard.users.data')
              ->toString(),
          ],
        ],
      ],
    ];
  }

  /**
   * Returns paginated users data.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response with users data.
   */
  public function getUsers(Request $request) {
    $page = $request->query->get('page', 1);
    $limit = $request->query->get('limit', 10);
    $search = $request->query->get('search', '');
    $role = $request->query->get('role', '');
    $status = $request->query->get('status', '');
    $sort_by = $request->query->get('sort_by', 'access');
    $sort_order = $request->query->get('sort_order', 'desc');

    // Create a clone of the query for counting.
    $count_query = $this->entityTypeManager->getStorage('user')->getQuery();
    $count_query->accessCheck(TRUE);
    $count_query->condition('uid', 1, '>');

    // Create the main query for fetching users.
    $query = $this->entityTypeManager->getStorage('user')->getQuery();
    $query->accessCheck(TRUE);
    $query->condition('uid', 1, '>');

    // Users with a role the current user may not manage are not listed.
    $protected_roles = $this->getProtectedRoleIds();
    if (!empty($protected_roles)) {
      $protected_query = $this->entityTypeManager->getStorage('user')->getQuery();
      $protected_query->accessCheck(TRUE);
      $protected_query->condition('roles', $protected_roles, 'IN');
      $protected_uids = $protected_query->execute();
      if (!empty($protected_uids)) {
        $count_query->condition('uid', $protected_uids, 'NOT IN');
        $query->condition('uid', $protected_uids, 'NOT IN');
      }
    }

    // Apply filters to both queries.
    if (!empty($search)) {
      $or = $query->orConditionGroup()
        ->condition('name', $search, 'CONTAINS')
        ->condition('mail', $search, 'CONTAINS');
      $query->condition($or);
      $count_query->condition($or);
    }

    if (!empty($role)) {
      $query->condition('roles', $role, '=');
      $count_query->condition('roles', $role, '=');
    }

    if (!empty($status)) {
      $query->condition('status', $status === 'active' ? 1 : 0, '=');
      $count_query->condition('status', $status === 'active' ? 1 : 0, '=');
    }

    // Get total count for pagination.
    $total = $count_query->count()->execute();

    // Add sorting to the main query.
    if (!empty($sort_by) && in_array(strtolower($sort_order), [
        'asc',
        'desc',
      ])) {
      $query->sort($sort_by, $sort_order);
    }

    // Add pager to the main query.
    $query->range(($page - 1) * $limit, $limit);

    // Get user IDs.
    $uids = $query->execute();

    // Load users.
    $users = $this->entityTypeManager->getStorage('user')->loadMultiple($uids);

    // Get current user roles outside the loop.
    $currentUser = $this->currentUser;
    $user_roles = $currentUser->getRoles();

    $data = [];
    $date_formatter = \Drupal::service('date.formatter');
    foreach ($users as $user) {
      /** @var \Drupal\user\UserInterface $user */
      $roles = $user->getRoles(TRUE);
      $role_names = array_map(function ($role) {
        return $this->t($role);
      }, $roles);

      $last_access = $user->getLastAccessedTime();
      $last_access_formatted = $last_access ? $date_formatter->format($last_access, 'short') : $this->t('Never');

      $data[] = [
        'id' => $user->id(),
        'name' => $user->getDisplayName(),
        'email' => $user->getEmail(),
        'roles' => implode(', ', $role_names),
        'status' => $user->isActive() ? 'active' : 'inactive',
        'status_label' => $user->isActive() ? $this->t('Active') : $this->t('Inactive'),
        'last_access' => $last_access_formatted,
      ];
    }

    // Only load roles if user is admin
    $role_options = [];
    if ($this->isCurrentUserAdmin()) {
      $roles = Role::loadMultiple();
      foreach ($roles as $role_id => $role) {
        if ($role_id !== 'anonymous' && $role_id !== 'authenticated') {
          $role_options[$role_id] = $role->label();
        }
      }
    }

    return new JsonResponse([
      'data' => $data,
      'total' => $total,
      'page' => $page,
      'limit' => $limit,
      'pages' => ceil($total / $limit),
      'roles' => $role_options,
      'current_user_role' => $user_roles,

    ]);
  }

  /**
   * Deletes multiple users.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  public function deleteUsers(Request $request) {
    $content = json_decode($request->getContent(), TRUE);
    $userIds = $content['userIds'] ?? [];

    if (in_array(1, $userIds)) {
      return new JsonResponse(['message' => 'Action not permitted'], Response::HTTP_FORBIDDEN);
    }

    if (empty($userIds)) {
      return new JsonResponse(['message' => 'No users specified'], Response::HTTP_BAD_REQUEST);
    }

    try {
      $storage = $this->entityTypeManager->getStorage('user');
      $users = $storage->loadMultiple($userIds);
      // Nothing is deleted if one of the users may not be managed.
      foreach ($users as $user) {
        if (!$this->canManageUser($user)) {
          return new JsonResponse(['message' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }
      }
      $storage->delete($users);

      return new JsonResponse(['message' => 'Users deleted successfully']);
    }
    catch (\Exception $e) {
      return new JsonResponse(['message' => 'Error deleting users'], Response::HTTP_INTERNAL_SERVER_ERROR);
    }
  }

  /**
   * Returns the user update page.
   *
   * @param int $userId
   *   The user ID.
   *
   * @return array
   *   A render array for the user update page.
   */
  public function pageUpdate($userId) {
    // Only load roles if user is admin
    $role_options = [];
    if ($this->isCurrentUserAdmin()) {
      $roles = Role::loadMultiple();
      foreach ($roles as $role_id => $role) {
        if ($role_id !== 'anonymous' && $role_id !== 'authenticated') {
          $role_options[$role_id] = $role->label();
        }
      }
    }
    // Check if the user exists
    $user = $this->entityTypeManager->getStorage('user')->load($userId);
    if (!$user) {
      throw new NotFoundHttpException('User not found.');
    }

    // The target user must have no permission the current user does not have.
    if (!$this->canManageUser($user)) {
      throw new AccessDeniedHttpException('Access denied');
    }

    $user_data = [
      'id' => $user->id(),
      'name' => $user->getDisplayName(),
      'email' => $user->getEmail(),
      'roles' => $user->getRoles(),
      'status' => $user->isActive(),
      'status_label' => $user->isActive() ? $this->t('Active') : $this->t('Inactive'),
    ];

    $currentUser = $this->entityTypeManager->getStorage('user')->load($userId);

    if (!$currentUser instanceof UserInterface) {
      throw new NotFoundHttpException();
    }

    // Render the page with the user ID
    return [
      '#theme' => 'vactory_dashboard_update_user',
      '#userId' => $userId, // Passing userId to the template
      '#user_data' => $user_data,
      '#roles' => $role_options,
      '#attached' => [
        'library' => ['vactory_dashboard/alpine-users-edit'],
        'drupalSettings' => [
          'vactoryDashboard' => [
            'editPath' => Url::fromRoute('vactory_dashboard.settings.user.edit', ['userId' => $userId])
              ->toString(),
            'listPath' => Url::fromRoute('vactory_dashboard.users')
              ->toString(),
          ],
        ],
      ],
    ];
  }

  /**
   * Returns the edit user page.
   *
   * @param int $userId
   *   The user ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response with user data.
   */
  public function editUserPage($userId) {
    $user = $this->entityTypeManager->getStorage('user')->load($userId);

    if (!$user) {
      throw new NotFoundHttpException('Utilisateur non trouvé.');
    }

    // The target user must have no permission the current user does not have.
    if (!$this->canManageUser($user)) {
      return new JsonResponse(['message' => 'Access denied.'], Response::HTTP_FORBIDDEN);
    }

    // Only load roles if user is admin
    $role_options = [];
    if ($this->isCurrentUserAdmin()) {
      $roles = Role::loadMultiple();
      foreach ($roles as $role_id => $role) {
        if ($role_id !== 'anonymous' && $role_id !== 'authenticated') {
          $role_options[$role_id] = $role->label();
        }
      }
    }

    $user_data = [
      'id' => $user->id(),
      'name' => $user->getDisplayName(),
      'email' => $user->getEmail(),
      'roles' => $user->getRoles(),
      'status' => $user->isActive(),
      'status_label' => $user->isActive() ? $this->t('Active') : $this->t('Inactive'),
    ];

    return new JsonResponse([
      'user' => $user_data,
      'roles' => $role_options,
    ]);
  }

  /**
   * Edits a user.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   * @param int $userId
   *   The user ID.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  public function editUser(Request $request, $userId) {
    $data = json_decode($request->getContent(), TRUE);

    if (!$data) {
      return new JsonResponse(['message' => 'Invalid JSON data'], Response::HTTP_BAD_REQUEST);
    }

    // Validation des champs
    $validator = Validation::createValidator();
    $violations = [];

    // Username : si défini
    if (isset($data['name'])) {
      $nameViolations = $validator->validate($data['name'], [
        new Assert\NotBlank(),
        new Assert\Length(['min' => 4, 'max' => 64]),
      ]);

      if (count($nameViolations)) {
        $violations['name'] = (string) $nameViolations[0]->getMessage();
      }
      elseif (!preg_match("/^[A-Za-z0-9 .@'_-]+$/", $data['name'])) {
        $violations['name'] = "Invalid username. Only letters, numbers, spaces, ., -, _, @, and apostrophes are allowed.";
      }
    }

    // Email : si défini
    if (isset($data['email'])) {
      $emailViolations = $validator->validate($data['email'], [
        new Assert\NotBlank(),
        new Assert\Email(),
      ]);

      if (count($emailViolations)) {
        $violations['email'] = (string) $emailViolations[0]->getMessage();
      }
    }

    // Si erreurs, retour immédiat
    if (!empty($violations)) {
      return new JsonResponse([
        'message' => 'Validation failed',
        'errors' => $violations,
      ], Response::HTTP_BAD_REQUEST);
    }

    /** @var \Drupal\user\UserInterface $user */
    $user = $this->entityTypeManager->getStorage('user')->load($userId);
    if (!$user) {
      return new JsonResponse(['message' => 'User not found'], Response::HTTP_NOT_FOUND);
    }

    // The target user must have no permission the current user does not have.
    if (!$this->canManageUser($user)) {
      return new JsonResponse(['message' => 'Access denied.'], Response::HTTP_FORBIDDEN);
    }

    // Mise à jour des champs si présents
    if (isset($data['name'])) {
      $user->setUsername($data['name']);
    }

    if (isset($data['email'])) {
      $user->setEmail($data['email']);
    }

    if (isset($data['roles'])) {
      // Security check: prevent non-admin users from modifying roles at all
      if (!$this->isCurrentUserAdmin()) {
        return new JsonResponse([
          'message' => 'Access denied: You cannot modify user roles',
          'errors' => ['roles' => 'You do not have permission to modify user roles']
        ], Response::HTTP_FORBIDDEN);
      }

      $user->set('roles', $data['roles']);
    }

    if (isset($data['status'])) {
      $user->set('status', (bool) $data['status']);
    }

    $user->save();

    return new JsonResponse(['message' => 'User updated successfully']);
  }

  /**
   * Returns the required text fields added to the accounts by the site.
   *
   * The creation form asks for them (for instance a first and a last name),
   * as the form of the core does.
   *
   * @return string[]
   *   The field labels, keyed by field name.
   */
  protected function getRequiredTextFields() {
    $fields = [];
    foreach ($this->entityFieldManager->getFieldDefinitions('user', 'user') as $field_name => $definition) {
      if ($definition instanceof FieldConfigInterface && $definition->isRequired() && $definition->getType() === 'string') {
        $fields[$field_name] = (string) $definition->getLabel();
      }
    }
    return $fields;
  }

  /**
   * Returns the account creation page.
   *
   * @return array
   *   A render array for the account creation page.
   */
  public function pageCreate() {
    return [
      '#theme' => 'vactory_dashboard_create_user',
      '#roles' => $this->getAssignableRoles(),
      '#fields' => $this->getRequiredTextFields(),
      '#attached' => [
        'library' => ['vactory_dashboard/alpine-users-create'],
        'drupalSettings' => [
          'vactoryDashboard' => [
            'createPath' => Url::fromRoute('vactory_dashboard.users.create')
              ->toString(),
            'listPath' => Url::fromRoute('vactory_dashboard.users')
              ->toString(),
          ],
        ],
      ],
    ];
  }

  /**
   * Creates an account.
   *
   * The body is JSON: name, email, password (empty: a random password is
   * stored and the account gets the mail of the core with a one-time login
   * link), notify (send that mail with a password too), status, roles and
   * fields (the required text fields of the site, keyed by field name). A
   * user without administrator role only gives the roles it may manage (see
   * ::getAssignableRoles()): another role is refused (403) and nothing is
   * created. The password is never sent back.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response: the ID of the account (201), or the errors.
   */
  public function createUser(Request $request) {
    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data)) {
      return new JsonResponse(['message' => 'Invalid JSON data'], Response::HTTP_BAD_REQUEST);
    }

    $roles = $data['roles'] ?? [];
    $role_error = $this->checkRequestedRoles($roles);
    if ($role_error) {
      return $role_error;
    }

    $name = is_string($data['name'] ?? NULL) ? trim($data['name']) : '';
    $email = is_string($data['email'] ?? NULL) ? trim($data['email']) : '';
    $password = is_string($data['password'] ?? NULL) ? $data['password'] : '';
    $violations = $this->validateNewAccount($name, $email, $password);

    $values = [
      'name' => $name,
      'mail' => $email,
      'init' => $email,
      'pass' => $password !== '' ? $password : $this->passwordGenerator->generate(32),
      'status' => (bool) ($data['status'] ?? TRUE),
      'roles' => array_values($roles),
    ];
    $text_fields = $this->getRequiredTextFields();
    foreach (array_keys($text_fields) as $field_name) {
      $value = $data['fields'][$field_name] ?? NULL;
      $values[$field_name] = is_string($value) && trim($value) !== '' ? trim($value) : NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->create($values);
    $violations += $this->entityViolations($user, $text_fields, $password === '');
    if ($violations) {
      return new JsonResponse([
        'message' => 'Validation failed',
        'errors' => $violations,
      ], Response::HTTP_BAD_REQUEST);
    }

    $user->save();
    $this->getLogger('user')->info('New user: %name %email.', [
      '%name' => $user->getAccountName(),
      '%email' => '<' . $user->getEmail() . '>',
    ]);

    return $this->notifyNewAccount($user, $password === '', !empty($data['notify']));
  }

  /**
   * Sends the mail of a new account, as asked, and answers the creation.
   *
   * Without password, the mail with the one-time login link is the only way
   * in: if it cannot be sent, the account, unusable, is deleted and the
   * creation fails (500) with the reason. With a password, a mail that cannot
   * be sent only gives a warning: the account works.
   *
   * @param \Drupal\user\UserInterface $user
   *   The saved account.
   * @param bool $generated_password
   *   TRUE if no password was given.
   * @param bool $notify
   *   TRUE if the mail is asked with a password.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response.
   */
  protected function notifyNewAccount(UserInterface $user, $generated_password, $notify) {
    if (!$generated_password && !$notify) {
      return new JsonResponse([
        'message' => 'User created successfully',
        'id' => (int) $user->id(),
        'mail_sent' => FALSE,
      ], Response::HTTP_CREATED);
    }

    $mail_sent = (bool) _user_mail_notify('register_admin_created', $user);
    if ($mail_sent) {
      return new JsonResponse([
        'message' => 'User created successfully',
        'id' => (int) $user->id(),
        'mail_sent' => TRUE,
      ], Response::HTTP_CREATED);
    }

    if ($generated_password) {
      $this->getLogger('user')->error('The account %name was not created: the e-mail with its login link could not be sent.', [
        '%name' => $user->getAccountName(),
      ]);
      $user->delete();
      return new JsonResponse([
        'message' => 'The e-mail with the login link could not be sent: the account was not created.',
        'errors' => [
          'form' => "L'e-mail avec le lien de connexion n'a pas pu être envoyé : le compte n'a pas été créé. Saisissez un mot de passe pour le créer, ou réessayez plus tard.",
        ],
      ], Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    return new JsonResponse([
      'message' => 'User created successfully',
      'id' => (int) $user->id(),
      'mail_sent' => FALSE,
      'warning' => "Le compte a été créé, mais l'e-mail de notification n'a pas pu être envoyé.",
    ], Response::HTTP_CREATED);
  }

  /**
   * Returns the violations of the constraints of the account entity.
   *
   * Constraints of the core (unique name and e-mail, name format) and of the
   * site (required fields, password policy).
   *
   * @param \Drupal\user\UserInterface $user
   *   The new account.
   * @param string[] $text_fields
   *   The required text fields of the form, keyed by field name.
   * @param bool $generated_password
   *   TRUE if the password was generated: the user chooses its own password
   *   with the one-time login link, its constraints do not apply here.
   *
   * @return string[]
   *   The error messages, keyed by field of the form.
   */
  protected function entityViolations(UserInterface $user, array $text_fields, $generated_password) {
    $violations = [];
    $fields = ['name' => 'name', 'mail' => 'email', 'pass' => 'password'] + array_combine(array_keys($text_fields), array_keys($text_fields));
    foreach ($user->validate() as $violation) {
      $property = strtok($violation->getPropertyPath(), '.');
      if ($property === 'pass' && $generated_password) {
        continue;
      }
      $message = strip_tags((string) $violation->getMessage());
      if (isset($fields[$property])) {
        $violations[$fields[$property]] ??= $message;
        continue;
      }
      // A field the form does not show: name it.
      $label = $user->hasField($property) ? $user->getFieldDefinition($property)->getLabel() : $property;
      $violations['form'] ??= $label . ' : ' . $message;
    }
    return $violations;
  }

  /**
   * Checks the roles requested for a new account.
   *
   * @param mixed $roles
   *   The roles of the request.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   The error response, or NULL if the current user may give these roles.
   */
  protected function checkRequestedRoles($roles) {
    if (!is_array($roles)) {
      return new JsonResponse([
        'message' => 'Validation failed',
        'errors' => ['roles' => 'Invalid roles.'],
      ], Response::HTTP_BAD_REQUEST);
    }
    $existing = array_diff(
      array_keys($this->entityTypeManager->getStorage('user_role')->loadMultiple()),
      [RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID]
    );
    foreach ($roles as $role_id) {
      if (!is_string($role_id) || !in_array($role_id, $existing, TRUE)) {
        return new JsonResponse([
          'message' => 'Validation failed',
          'errors' => ['roles' => 'Unknown role.'],
        ], Response::HTTP_BAD_REQUEST);
      }
    }
    if (array_diff($roles, array_keys($this->getAssignableRoles()))) {
      return new JsonResponse([
        'message' => 'Access denied: you cannot give one of these roles',
        'errors' => ['roles' => 'You cannot give one of these roles.'],
      ], Response::HTTP_FORBIDDEN);
    }
    return NULL;
  }

  /**
   * Validates the name, e-mail and password of a new account.
   *
   * @param string $name
   *   The user name.
   * @param string $email
   *   The e-mail.
   * @param string $password
   *   The password, empty to send the one-time login link.
   *
   * @return string[]
   *   The error messages, keyed by field.
   */
  protected function validateNewAccount($name, $email, $password) {
    $validator = Validation::createValidator();
    $violations = [];

    $name_violations = $validator->validate($name, [
      new NotBlank(),
      new Length(min: 4, max: 60),
    ]);
    if (count($name_violations)) {
      $violations['name'] = (string) $name_violations[0]->getMessage();
    }
    elseif (!preg_match("/^[A-Za-z0-9 .@'_-]+$/", $name)) {
      $violations['name'] = "Invalid username. Only letters, numbers, spaces, ., -, _, @, and apostrophes are allowed.";
    }

    $email_violations = $validator->validate($email, [
      new NotBlank(),
      new Email(),
    ]);
    if (count($email_violations)) {
      $violations['email'] = (string) $email_violations[0]->getMessage();
    }

    if ($password !== '' && mb_strlen($password) < 8) {
      $violations['password'] = 'The password must have at least 8 characters.';
    }
    return $violations;
  }

}
