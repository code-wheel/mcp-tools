<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_moderation\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_moderation\Service\ModerationService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * What waits for a person, and who may act on it.
 */
#[Tool(
  id: 'mcp_moderation_review_queue',
  label: new TranslatableMarkup('Review Queue'),
  description: new TranslatableMarkup('What waits for a person in the moderation workflows: every state that is not published and not a default revision (draft or review, not archived), its content oldest first, the moves out of it and, with "administer permissions", the roles that may make each. Only content the user may see.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'workflow' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workflow'),
      description: new TranslatableMarkup('One workflow by machine name. Default: all of them.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Items per state (default 50).'),
      required: FALSE,
      default_value: 50,
    ),
  ],
  output_definitions: [
    'total' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total'),
      description: new TranslatableMarkup('How many items wait, in all states.'),
    ),
    'queue' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Queue'),
      description: new TranslatableMarkup('Per waiting state: workflow, state, label, total, items (oldest first), transitions (id, label, to, and roles for who may administer permissions).'),
    ),
  ],
)]
class GetReviewQueue extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'moderation';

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
    $workflow = isset($input['workflow']) ? (string) $input['workflow'] : NULL;
    return $this->moderationService->getReviewQueue($workflow, (int) ($input['limit'] ?? 50));
  }

}
