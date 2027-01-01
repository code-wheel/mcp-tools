<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_batch\Plugin\tool\Tool;

use Drupal\mcp_tools_batch\Service\BatchService;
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
  id: 'mcp_batch_assign_role',
  label: new TranslatableMarkup('Batch Assign Role to Users'),
  description: new TranslatableMarkup('Assign a role to multiple users at once. Maximum 50 users per operation.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'role' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Role'),
      description: new TranslatableMarkup('The machine name of the role to assign (e.g., "editor", "content_editor"). An administrator role cannot be assigned.'),
      required: TRUE,
    ),
    'user_ids' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('User IDs'),
      description: new TranslatableMarkup('Array of user IDs to assign the role to.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'role' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Role'),
      description: new TranslatableMarkup('Role machine name that was assigned.'),
    ),
    'total_requested' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total Requested'),
      description: new TranslatableMarkup('Number of users requested for role assignment.'),
    ),
    'assigned_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Assigned Count'),
      description: new TranslatableMarkup('Number of users who received the role.'),
    ),
    'already_had_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Already Had Role Count'),
      description: new TranslatableMarkup('Number of users who already had the role.'),
    ),
    'error_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Error Count'),
      description: new TranslatableMarkup('Number of users that failed to receive the role.'),
    ),
    'assigned' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Assigned Users'),
      description: new TranslatableMarkup('Array of users with uid, username who received the role.'),
    ),
    'already_had' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Users Who Already Had Role'),
      description: new TranslatableMarkup('Array of users with uid, username who already had the role.'),
    ),
    'errors' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Errors'),
      description: new TranslatableMarkup('Array of errors with uid and error message for each failure.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Summary of the batch role assignment operation.'),
    ),
  ],
)]
class AssignRoleToUsers extends McpToolsToolBase implements AsksFirstInterface {

  protected const MCP_CATEGORY = 'batch';


  /**
   * The batch service.
   *
   * @var \Drupal\mcp_tools_batch\Service\BatchService
   */
  protected BatchService $batchService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->batchService = $container->get('mcp_tools_batch.batch');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $role = $input['role'] ?? '';
    $userIds = $input['user_ids'] ?? [];

    if (empty($role)) {
      return ['success' => FALSE, 'error' => 'Role is required.'];
    }

    if (empty($userIds)) {
      return ['success' => FALSE, 'error' => 'User IDs array is required.'];
    }

    return $this->batchService->assignRoleToUsers($role, $userIds);
  }

  /**
   * {@inheritdoc}
   */
  public function reasonToAsk(array $arguments): ?string {
    $role = $arguments['role'] ?? NULL;
    $userIds = $arguments['user_ids'] ?? NULL;
    return is_string($role) && $role !== '' && is_array($userIds) ? $this->batchService->whyAskForRole($role, $userIds) : NULL;
  }

}
