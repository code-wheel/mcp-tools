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
 * Creates or updates a language version of a term, a menu link and the like.
 */
#[Tool(
  id: 'mcp_translate_entity',
  label: new TranslatableMarkup('Translate Entity'),
  description: new TranslatableMarkup('Create or update one language version of a term, a menu link, a media item or another content entity that is not a node. Give the translated fields by name; a new version starts from the source for the rest. Needs Drupal translate permissions.'),
  operation: ToolOperation::Write,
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
      description: new TranslatableMarkup('The language code of the version, such as "fr". Not the source language.'),
      required: TRUE,
    ),
    'values' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Values'),
      description: new TranslatableMarkup('The translated fields, as an object: {"name": "Couleur"} for a term, {"title": "À propos"} for a menu link. mcp_translate_get_entity lists the fields.'),
      required: TRUE,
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
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language version that was made or updated.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('The label of that version now.'),
    ),
    'created' => new OutputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Created'),
      description: new TranslatableMarkup('TRUE when the version was made by this call, FALSE when it was updated.'),
    ),
    'fields_updated' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Fields updated'),
      description: new TranslatableMarkup('The fields that were set.'),
    ),
    'languages' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Languages'),
      description: new TranslatableMarkup('The language versions it has now.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('What was made or updated, and whether it waits for publishing.'),
    ),
  ],
)]
class TranslateEntity extends McpToolsToolBase {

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

  protected const MCP_WRITE_KIND = 'content';

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $values = $input['values'] ?? [];
    return $this->entityTranslation->translateEntity(
      (string) ($input['entity_type'] ?? ''),
      (int) ($input['id'] ?? 0),
      trim((string) ($input['language'] ?? '')),
      is_array($values) ? $values : [],
    );
  }

}
