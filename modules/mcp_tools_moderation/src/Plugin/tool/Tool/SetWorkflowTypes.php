<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_moderation\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_moderation\Service\ModerationService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Puts content types under a moderation workflow, or takes them out.
 */
#[Tool(
  id: 'mcp_moderation_set_workflow_types',
  label: new TranslatableMarkup('Set Workflow Content Types'),
  description: new TranslatableMarkup('Put content types under a content moderation workflow (add), or take them out (remove). A type is in one workflow at most, and is not taken out while its content waits in a draft. Changes how that content is published: it asks first.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'workflow' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workflow'),
      description: new TranslatableMarkup('The workflow by machine name, such as editorial (mcp_moderation_get_workflows lists them).'),
      required: TRUE,
    ),
    'add' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Add'),
      description: new TranslatableMarkup('Content types to put under it, by machine name, e.g. ["article", "page"].'),
      required: FALSE,
    ),
    'remove' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Remove'),
      description: new TranslatableMarkup('Content types to take out of it, by machine name, e.g. ["page"].'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'workflow' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workflow'),
      description: new TranslatableMarkup('The workflow.'),
    ),
    'content_types' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Content types'),
      description: new TranslatableMarkup('The content types it covers now.'),
    ),
  ],
)]
class SetWorkflowTypes extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'moderation';

  /**
   * A workflow is config: staging refuses it, config-only mode allows it.
   */
  protected const MCP_WRITE_KIND = AccessManager::WRITE_KIND_CONFIG;

  /**
   * The moderation service.
   */
  protected ModerationService $moderationService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->moderationService = $container->get('mcp_tools_moderation.moderation');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $list = static fn(mixed $value): array => array_values(array_filter(array_map('strval', (array) ($value ?? []))));
    return $this->moderationService->setWorkflowTypes((string) ($input['workflow'] ?? ''), $list($input['add'] ?? []), $list($input['remove'] ?? []));
  }

}
