<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_users\Plugin\tool\Tool;

use Drupal\mcp_tools_users\Service\UserService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_assign_user_roles',
  label: new TranslatableMarkup('Assign User Roles'),
  description: new TranslatableMarkup("Assign roles to a user. Administrator roles are blocked."),
  operation: ToolOperation::Write,
  input_definitions: [
    'uid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('User ID'),
      description: new TranslatableMarkup('User ID to assign roles to.'),
      required: TRUE,
    ),
    'roles' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Roles'),
      description: new TranslatableMarkup('Array of role machine names to add. Use mcp_tools_get_roles to see available roles. Administrator roles are blocked.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'uid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('User ID'),
      description: new TranslatableMarkup('The user ID.'),
    ),
    'username' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Username'),
      description: new TranslatableMarkup('The username.'),
    ),
    'roles' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Current Roles'),
      description: new TranslatableMarkup('All roles the user now has.'),
    ),
    'added_roles' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Added Roles'),
      description: new TranslatableMarkup('Roles that were newly added (excludes roles user already had).'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Success or error message.'),
    ),
  ],
)]
class AssignUserRoles extends McpToolsToolBase implements AsksFirstInterface {

  protected const MCP_CATEGORY = 'users';


  /**
   * The user service.
   *
   * @var \Drupal\mcp_tools_users\Service\UserService
   */
  protected UserService $userService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->userService = $container->get('mcp_tools_users.user');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $uid = $input['uid'] ?? 0;
    $roles = $input['roles'] ?? [];

    if (empty($uid)) {
      return ['success' => FALSE, 'error' => 'User ID (uid) is required.'];
    }
    if (empty($roles)) {
      return ['success' => FALSE, 'error' => 'At least one role is required.'];
    }

    return $this->userService->assignRoles((int) $uid, $roles);
  }

  /**
   * {@inheritdoc}
   */
  public function reasonToAsk(array $arguments): ?string {
    $uid = $arguments['uid'] ?? NULL;
    return is_numeric($uid) ? $this->userService->whyAskForRoles((int) $uid, $arguments['roles'] ?? NULL) : NULL;
  }

}
