<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Plugin\tool\Tool;

use Drupal\mcp_tools_structure\Service\RoleService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\AsksWhatGoesWithConfigTrait;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_structure_delete_role',
  label: new TranslatableMarkup('Delete Role'),
  description: new TranslatableMarkup('Delete a user role. Core roles and administrator roles cannot be deleted.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Role ID'),
      description: new TranslatableMarkup('Role machine name. The anonymous and authenticated roles and administrator roles cannot be deleted.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'id' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Deleted Role ID'),
      description: new TranslatableMarkup('Machine name of the deleted role.'),
    ),
    'affected_users' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Affected Users'),
      description: new TranslatableMarkup('Number of users who had this role (role was removed from them).'),
    ),
    'also_deleted' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Also deleted'),
      description: new TranslatableMarkup('Names of other config Drupal deleted because it depended on what was deleted, such as a placed block of a view or a view that lists a content type. Empty where nothing else went.'),
    ),
    'changed' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Changed'),
      description: new TranslatableMarkup('Names of config Drupal changed so that it goes on without what was deleted. Empty where nothing changed.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Confirmation or error message.'),
    ),
  ],
)]
class DeleteRole extends McpToolsToolBase implements AsksFirstInterface {

  use AsksWhatGoesWithConfigTrait;

  /**
   * {@inheritdoc}
   */
  protected function configToDelete(array $arguments): ?ConfigEntityInterface {
    return self::configEntity('user_role', $arguments['id'] ?? NULL);
  }

  protected const MCP_CATEGORY = 'structure';


  /**
   * The role service.
   *
   * @var \Drupal\mcp_tools_structure\Service\RoleService
   */
  protected RoleService $roleService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->roleService = $container->get('mcp_tools_structure.role');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $id = $input['id'] ?? '';

    if (empty($id)) {
      return ['success' => FALSE, 'error' => 'Role id is required.'];
    }

    return $this->roleService->deleteRole($id);
  }

}
