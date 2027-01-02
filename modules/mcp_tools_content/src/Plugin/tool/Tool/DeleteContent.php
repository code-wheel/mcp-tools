<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_content\Plugin\tool\Tool;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\mcp_tools_content\Service\ContentService;
use Drupal\mcp_tools_translate\Service\ContentTranslationAccess;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_delete_content',
  label: new TranslatableMarkup('Delete Content'),
  description: new TranslatableMarkup('Delete a node, or a single language version (translation) of a node. Deleting the whole node requires the explicit confirm_delete_all flag and removes ALL translations at once (soft-deleted to the trash when the Trash module is enabled). Passing language deletes ONLY that translation and keeps every other language intact.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node ID to delete (or to delete a translation from).'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('Language code of the single translation to delete (e.g. "it"). All other language versions of the node are kept. The source language of a node cannot be deleted while translations exist. Mutually exclusive with confirm_delete_all.'),
      required: FALSE,
    ),
    'confirm_delete_all' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Confirm full delete'),
      description: new TranslatableMarkup("Required to delete the ENTIRE node including every translation. Without this flag (and without language), the call is rejected and lists the node's language versions."),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The affected node ID.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('The title of the affected node.'),
    ),
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Deleted language'),
      description: new TranslatableMarkup('Language code of the deleted translation (single-translation delete only).'),
      required: FALSE,
    ),
    'languages_deleted' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Deleted languages'),
      description: new TranslatableMarkup('All language codes removed by this call.'),
    ),
    'remaining_languages' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Remaining languages'),
      description: new TranslatableMarkup('Language codes still present on the node after the call.'),
    ),
    'used_by' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Used by'),
      description: new TranslatableMarkup('The content that pointed at what was deleted and that you may see, up to 20: entity_type, id, label, field, and draft (true where only a draft that waits used it). It now shows nothing, or a link to nowhere, in its place.'),
    ),
    'used_by_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Used by, count'),
      description: new TranslatableMarkup('How many pieces of content used it, those you may not see included.'),
    ),
    'goes_with_it' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Went with it'),
      description: new TranslatableMarkup('A count for each kind of thing Drupal deleted along the way: menu_links, path_aliases, comments, replies, child_terms, redirects. Only the kinds there were; empty where nothing went, and where the Trash module keeps the content.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Confirmation message naming the affected language version(s).'),
    ),
  ],
)]
class DeleteContent extends McpToolsToolBase implements AsksFirstInterface {

  /**
   * {@inheritdoc}
   *
   * What uses the page and what goes with it, for the person who is asked.
   * Not for a delete of one language: the page stays.
   */
  public function reasonToAsk(array $arguments): ?string {
    if (trim((string) ($arguments['language'] ?? '')) !== '') {
      return NULL;
    }
    $node = $this->entityTypeManager->getStorage('node')->load((int) ($arguments['nid'] ?? 0));
    return $node instanceof ContentEntityInterface ? $this->whereUsed->question($node) : NULL;
  }

  protected const MCP_CATEGORY = 'content';


  /**
   * The content service.
   *
   * @var \Drupal\mcp_tools_content\Service\ContentService
   */
  protected ContentService $contentService;

  /**
   * Translation access checker, when mcp_tools_translate is installed.
   *
   * Optional soft dependency: single-translation deletes are gated by the
   * same per-bundle translate permission that created the translation. The
   * nullable type is safe without the submodule — the class is only
   * autoloaded when the container actually provides the service.
   *
   * @var \Drupal\mcp_tools_translate\Service\ContentTranslationAccess|null
   */
  protected ?ContentTranslationAccess $translationAccess = NULL;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Tells what uses an item, for the question before a delete.
   */
  protected WhereUsed $whereUsed;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->contentService = $container->get('mcp_tools_content.content');
    if ($container->has('mcp_tools_translate.access')) {
      $instance->translationAccess = $container->get('mcp_tools_translate.access');
    }
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->whereUsed = $container->get('mcp_tools.where_used');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $nid = $input['nid'] ?? 0;
    $language = trim((string) ($input['language'] ?? ''));
    $confirmDeleteAll = (bool) ($input['confirm_delete_all'] ?? FALSE);

    if (empty($nid)) {
      return ['success' => FALSE, 'error' => 'Node ID (nid) is required.'];
    }

    if ($language !== '' && $this->translationAccess !== NULL) {
      $node = $this->translationAccess->loadNode((int) $nid);
      if ($node !== NULL) {
        $denied = $this->translationAccess->checkTranslateAccess($node);
        if ($denied !== NULL) {
          return $denied;
        }
      }
    }

    return $this->contentService->deleteContent(
      (int) $nid,
      $language === '' ? NULL : $language,
      $confirmDeleteAll,
    );
  }

}
