<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_content\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_content\Service\RevisionService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Compare Revisions: the revisions of content (editor lead 5).
 */
#[Tool(
  id: 'mcp_content_compare_revisions',
  label: new TranslatableMarkup('Compare Revisions'),
  description: new TranslatableMarkup('The fields that differ between two revisions of a node, each value before and after, cut to 300 characters. Ids from mcp_content_list_revisions.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node.'),
      required: TRUE,
    ),
    'from' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('From'),
      description: new TranslatableMarkup('The older revision ID.'),
      required: TRUE,
    ),
    'to' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('To'),
      description: new TranslatableMarkup('The newer revision ID.'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version to compare, such as fr. Default: the source language.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node.'),
    ),
    'changes' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Changes'),
      description: new TranslatableMarkup('Field name to its value in from and in to.'),
    ),
  ],
)]
class CompareRevisions extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'content';

  /**
   * The revision service.
   */
  protected RevisionService $revisionService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->revisionService = $container->get('mcp_tools_content.revisions');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $language = isset($input['language']) && $input['language'] !== '' ? (string) $input['language'] : NULL;
    return $this->revisionService->compareRevisions((int) ($input['nid'] ?? 0), (int) ($input['from'] ?? 0), (int) ($input['to'] ?? 0), $language);
  }

}
