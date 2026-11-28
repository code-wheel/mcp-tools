<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_content\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_content\Service\ContentService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Changes a part of a text field without sending the whole text back.
 */
#[Tool(
  id: 'mcp_content_edit_text',
  label: new TranslatableMarkup('Edit Part of a Text'),
  description: new TranslatableMarkup('Change a part of a text field of a node (the body too) without sending the whole text: find words and replace them, or add text at the end or the start. One kind of change a call. The source language; saved as mcp_update_content saves, a new revision.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'nid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node to change.'),
      required: TRUE,
    ),
    'field' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field'),
      description: new TranslatableMarkup('The text field, such as body or field_summary, or title.'),
      required: TRUE,
    ),
    'find' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Find'),
      description: new TranslatableMarkup('The text to replace, exactly as stored (HTML too). It has to be there once, or give all.'),
      required: FALSE,
    ),
    'replace_with' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Replace with'),
      description: new TranslatableMarkup('What goes in its place. Empty takes the text out.'),
      required: FALSE,
    ),
    'all' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('All'),
      description: new TranslatableMarkup('Replace every place the text is, not only one.'),
      required: FALSE,
      default_value: FALSE,
    ),
    'append' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Append'),
      description: new TranslatableMarkup('Text to add at the end.'),
      required: FALSE,
    ),
    'prepend' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Prepend'),
      description: new TranslatableMarkup('Text to add at the start.'),
      required: FALSE,
    ),
    'delta' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Value'),
      description: new TranslatableMarkup('Which value of a field that has several, from 0.'),
      required: FALSE,
      default_value: 0,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version whose text to change, such as fr. Default: the source language.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'nid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('The node that was changed.'),
    ),
    'title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Title'),
      description: new TranslatableMarkup('Its title, after the change.'),
    ),
    'field' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field'),
      description: new TranslatableMarkup('The field that was changed.'),
    ),
    'replaced' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Replaced'),
      description: new TranslatableMarkup('How many places were replaced; 0 when text was added.'),
    ),
    'length' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Length'),
      description: new TranslatableMarkup('The length of the text now, in characters.'),
    ),
    'revision_id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Revision ID'),
      description: new TranslatableMarkup('The revision the change made.'),
    ),
    'draft' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Draft'),
      description: new TranslatableMarkup('TRUE when the change went to a draft that waits for publishing.'),
    ),
    'live_title' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Live title'),
      description: new TranslatableMarkup('The title of what is live, when the change went to a draft.'),
    ),
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version that was changed.'),
    ),
  ],
)]
class EditText extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'content';

  /**
   * The content service.
   */
  protected ContentService $contentService;

  /**
   * The translation service, when mcp_tools_translate is installed.
   *
   * It saves a change in another language than the source one.
   *
   * @var \Drupal\mcp_tools_translate\Service\ContentTranslationService|null
   */
  protected ?object $translationService = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->contentService = $container->get('mcp_tools_content.content');
    if ($container->has('mcp_tools_translate.translation')) {
      $instance->translationService = $container->get('mcp_tools_translate.translation');
    }
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $edit = array_intersect_key($input, array_flip(['find', 'replace_with', 'all', 'append', 'prepend']));
    $language = trim((string) ($input['language'] ?? ''));
    $save = $this->translationService === NULL ? NULL : fn(int $nid, string $langcode, array $updates): array => $this->translationService->updateTranslation($nid, $langcode, $updates);
    return $this->contentService->editText((int) ($input['nid'] ?? 0), (string) ($input['field'] ?? ''), $edit, (int) ($input['delta'] ?? 0), $language !== '' ? $language : NULL, $save);
  }

}
