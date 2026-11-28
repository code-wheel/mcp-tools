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
 * Restore Revision: the revisions of content (editor lead 5).
 */
#[Tool(
  id: 'mcp_content_restore_revision',
  label: new TranslatableMarkup('Restore Revision'),
  description: new TranslatableMarkup('Restore an earlier revision of a node as a new revision. One language is put back, the source language or the one given; the others stay as they are. On moderated content the restored version waits as a draft. Needs the permission to revert revisions.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node.'),
      required: TRUE,
    ),
    'revision_id' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Revision ID'),
      description: new TranslatableMarkup('The revision to restore, from mcp_content_list_revisions. Not the current one.'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version to put back, such as fr. Default: the source language. A revision that did not change it is refused.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node.'),
    ),
    'revision_id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Revision ID'),
      description: new TranslatableMarkup('The new revision.'),
    ),
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language that was put back.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('Its title.'),
    ),
    'draft' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Draft'),
      description: new TranslatableMarkup('TRUE when it waits as a draft (moderated content).'),
    ),
  ],
)]
class RestoreRevision extends McpToolsToolBase {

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
    return $this->revisionService->restoreRevision((int) ($input['nid'] ?? 0), (int) ($input['revision_id'] ?? 0), $language);
  }

}
