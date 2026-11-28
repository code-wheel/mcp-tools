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
 * Reads the translatable text of one configuration.
 */
#[Tool(
  id: 'mcp_translate_get_config',
  label: new TranslatableMarkup('Get Translatable Configuration'),
  description: new TranslatableMarkup('The text in one configuration that can be translated (a site name, a menu title, a label), by key, and with a language the text that language has now.'),
  operation: ToolOperation::Read,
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
      description: new TranslatableMarkup('A language code such as "fr", to also get the text that language has now.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Configuration name'),
      description: new TranslatableMarkup('The configuration.'),
    ),
    'source_language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Source language'),
      description: new TranslatableMarkup('The language the configuration is written in.'),
    ),
    'language' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Language'),
      description: new TranslatableMarkup('The language asked for, if any.'),
    ),
    'strings' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Texts'),
      description: new TranslatableMarkup('By key (dots for nesting): source, and with a language translation (null when it has none).'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Message'),
      description: new TranslatableMarkup('How many texts, and the tool to translate with.'),
    ),
  ],
)]
class GetTranslatableConfig extends McpToolsToolBase {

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

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $language = isset($input['language']) && $input['language'] !== '' ? (string) $input['language'] : NULL;
    return $this->configTranslation->getStrings(trim((string) ($input['name'] ?? '')), $language);
  }

}
