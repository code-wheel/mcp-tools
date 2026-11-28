<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_translate\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_translate\Service\ConfigTranslationService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets the text of one language for one configuration.
 */
#[Tool(
  id: 'mcp_translate_config',
  label: new TranslatableMarkup('Translate Configuration'),
  description: new TranslatableMarkup('Set the text of one language for a configuration: a site name, a menu title, the label of a content type or a field. The configuration itself does not change. Needs the core module Configuration Translation and its permission.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Configuration name'),
      description: new TranslatableMarkup('Such as "system.site", "system.menu.main", "node.type.article" or "field.field.node.article.body". mcp_tools_list_config lists the names by prefix.'),
      required: TRUE,
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language code of the translation, such as "fr". Not the language the configuration is written in.'),
      required: TRUE,
    ),
    'values' => new InputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Values'),
      description: new TranslatableMarkup('The translated texts by key, as an object: {"name": "Mon site"}. Keys from mcp_translate_get_config. An empty text takes that translation back.'),
      required: TRUE,
    ),
  ],
  output_definitions: [
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Configuration name'),
      description: new TranslatableMarkup('The configuration.'),
    ),
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language of the translation.'),
    ),
    'set' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Set'),
      description: new TranslatableMarkup('The keys whose translation was set.'),
    ),
    'cleared' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Taken back'),
      description: new TranslatableMarkup('The keys whose translation was taken back.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('What was set and what was taken back.'),
    ),
  ],
)]
class TranslateConfig extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'translation';

  /**
   * The config translation service.
   */
  protected ConfigTranslationService $configTranslation;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->configTranslation = $container->get('mcp_tools_translate.config_translation');
    return $instance;
  }

  protected const MCP_WRITE_KIND = 'config';

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $values = $input['values'] ?? [];
    return $this->configTranslation->translate(
      trim((string) ($input['name'] ?? '')),
      trim((string) ($input['language'] ?? '')),
      is_array($values) ? $values : [],
    );
  }

}
