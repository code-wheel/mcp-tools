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
 * List Revisions: the revisions of content (editor lead 5).
 */
#[Tool(
  id: 'mcp_content_list_revisions',
  label: new TranslatableMarkup('List Revisions'),
  description: new TranslatableMarkup('The revisions of a node, newest first: id, time, author, log message, title, and which is live (current) and newest (latest). Content in more than one language: the revisions that changed one of them, the source language or the one given. Needs the permission to view its revisions.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node.'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version whose revisions to list, such as fr. Default: the source language.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('How many, newest first (default 20).'),
      required: FALSE,
      default_value: 20,
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node.'),
    ),
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language the revisions are of.'),
    ),
    'total' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total'),
      description: new TranslatableMarkup('How many revisions it has.'),
    ),
    'revisions' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Revisions'),
      description: new TranslatableMarkup('revision_id, time, author, log, title (null where this user may not see that revision), current, latest, published.'),
    ),
  ],
)]
class ListRevisions extends McpToolsToolBase {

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
    return $this->revisionService->listRevisions((int) ($input['nid'] ?? 0), (int) ($input['limit'] ?? 20), $language);
  }

}
