<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_translate\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_translate\Service\EntityTranslationService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reads the translatable fields of a term, a menu link and the like.
 */
#[Tool(
  id: 'mcp_translate_get_entity',
  label: new TranslatableMarkup('Get Translatable Entity'),
  description: new TranslatableMarkup('The translatable fields of a term, a menu link, a media item or another content entity that is not a node, with the source text and, with a language, the text that version has now.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'entity_type' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity type'),
      description: new TranslatableMarkup('Such as "taxonomy_term", "menu_link_content", "media" or "block_content". Not "node": content has mcp_translate_content.'),
      required: TRUE,
    ),
    'id' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('ID'),
      description: new TranslatableMarkup('The ID of the term, menu link or other entity.'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('A language code such as "fr", to also get what that version holds now.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'entity_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Entity type'),
      description: new TranslatableMarkup('The entity type.'),
    ),
    'id' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('ID'),
      description: new TranslatableMarkup('The entity ID.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Its label in the source language.'),
    ),
    'bundle' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Bundle'),
      description: new TranslatableMarkup('Its bundle, such as the vocabulary of a term.'),
    ),
    'source_language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Source language'),
      description: new TranslatableMarkup('The language it was made in.'),
    ),
    'languages' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Languages'),
      description: new TranslatableMarkup('The language versions that are live.'),
    ),
    'translation_enabled' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Translation enabled'),
      description: new TranslatableMarkup('Whether the site translates this bundle. When not, a person enables it first.'),
    ),
    'fields' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Fields'),
      description: new TranslatableMarkup('By field name: label, type, source (the source text) and, with a language, translation (that version now, or null).'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('How many fields, and the tool to translate with.'),
    ),
  ],
)]
class GetTranslatableEntity extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'translation';

  /**
   * The entity translation service.
   */
  protected EntityTranslationService $entityTranslation;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->entityTranslation = $container->get('mcp_tools_translate.entity_translation');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $language = isset($input['language']) && $input['language'] !== '' ? (string) $input['language'] : NULL;
    return $this->entityTranslation->getTranslatable((string) ($input['entity_type'] ?? ''), (int) ($input['id'] ?? 0), $language);
  }

}
