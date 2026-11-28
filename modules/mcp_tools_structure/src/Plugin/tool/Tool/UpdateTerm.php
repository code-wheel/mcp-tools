<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_structure\Service\TaxonomyManagementService;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Renames, moves or reweighs a taxonomy term.
 */
#[Tool(
  id: 'mcp_structure_update_term',
  label: new TranslatableMarkup('Update Term'),
  description: new TranslatableMarkup('Rename a taxonomy term, move it under another term or to the top level, or change its description or weight.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'tid' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Term ID'),
      description: new TranslatableMarkup('The term to change. mcp_structure_get_vocabulary lists terms with their ids.'),
      required: TRUE,
    ),
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('New name'),
      description: new TranslatableMarkup('The new name. Another term of the vocabulary may not have it.'),
      required: FALSE,
    ),
    'parent' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('New parent'),
      description: new TranslatableMarkup('The new parent term, by id or by name. 0 for the top level. Not the term itself or one of its children.'),
      required: FALSE,
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('The new description.'),
      required: FALSE,
    ),
    'weight' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Weight'),
      description: new TranslatableMarkup('Sort order weight. Lower values appear first.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'tid' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Term ID'),
      description: new TranslatableMarkup('ID of the term.'),
    ),
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Term Name'),
      description: new TranslatableMarkup('Its name now.'),
    ),
    'vocabulary' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Vocabulary'),
      description: new TranslatableMarkup('Its vocabulary.'),
    ),
    'parent' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Parent'),
      description: new TranslatableMarkup('Its parent term id now, 0 for the top level.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('What changed.'),
    ),
  ],
)]
class UpdateTerm extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'structure';
  protected const MCP_WRITE_KIND = 'content';

  /**
   * The taxonomy service.
   *
   * @var \Drupal\mcp_tools_structure\Service\TaxonomyManagementService
   */
  protected TaxonomyManagementService $taxonomyService;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->taxonomyService = $container->get('mcp_tools_structure.taxonomy');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $tid = (int) ($input['tid'] ?? 0);
    if ($tid <= 0) {
      return ['success' => FALSE, 'error' => 'tid is required: the id of the term to change.'];
    }
    $changes = [];
    foreach (['name', 'parent', 'description', 'weight'] as $key) {
      if (isset($input[$key]) && $input[$key] !== '') {
        $changes[$key] = $input[$key];
      }
    }
    return $this->taxonomyService->updateTerm($tid, $changes);
  }

}
