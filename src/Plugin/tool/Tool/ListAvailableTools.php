<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Plugin\tool\Tool;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolManager;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_tools_list_available',
  label: new TranslatableMarkup('List Available Tools'),
  description: new TranslatableMarkup('List all available MCP tools, optionally filtered by category or search term. Use this to discover what operations are available.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'category' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Category'),
      description: new TranslatableMarkup('Filter by category (e.g., content, structure, users, analysis, cache, cron).'),
      required: FALSE,
    ),
    'search' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Search'),
      description: new TranslatableMarkup('Search term to filter tools by ID, label, or description.'),
      required: FALSE,
    ),
    'include_descriptions' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Include Descriptions'),
      description: new TranslatableMarkup('Include tool descriptions in output (default: true).'),
      required: FALSE,
      default_value: TRUE,
    ),
  ],
  output_definitions: [
    'hint' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Hint'),
      description: new TranslatableMarkup('What to try when the list is not what was wanted.'),
      required: FALSE,
    ),
    'total_tools' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total Tools'),
      description: new TranslatableMarkup('Number of tools matching the filters.'),
    ),
    'categories' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Categories'),
      description: new TranslatableMarkup('Tool counts by category. Use category names to filter further.'),
    ),
    'tools' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Tools'),
      description: new TranslatableMarkup('Array of tools with id, category, and description. Use id to call the tool.'),
    ),
  ],
)]
class ListAvailableTools extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'discovery';


  /**
   * The tool plugin manager.
   */
  protected ToolManager $toolManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->toolManager = $container->get('plugin.manager.tool');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    $category = $input['category'] ?? NULL;
    // Treat "all" or "" as no filter — common LLM shorthands for "everything".
    $category = ($category === 'all' || $category === '') ? NULL : $category;
    $search = $input['search'] ?? NULL;
    $includeDescriptions = $input['include_descriptions'] ?? TRUE;

    $definitions = $this->toolManager->getDefinitions();
    $tools = [];
    $categories = [];

    foreach ($definitions as $id => $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }

      // MCP Tools' own tools, by module: a tool ID of another module can
      // start with mcp_ too (review of beta34, 2026-11-28). Not the
      // gateway's tools for MCP Server, which are not offered here.
      if (!OtherModules::offered($definition, FALSE)) {
        continue;
      }

      // Only what this session may call, as the tool list shows it: a
      // read-scope session got the names and descriptions of admin tools.
      if (isset($this->accessManager) && !$this->accessManager->listsTool($definition)) {
        continue;
      }

      $toolCategory = $this->getToolCategory($definition);

      // Filter by category if specified.
      if ($category && strtolower($toolCategory) !== strtolower($category)) {
        continue;
      }

      // Filter by search term if specified.
      if ($search) {
        $searchLower = strtolower($search);
        $idMatch = str_contains(strtolower($id), $searchLower);
        $labelMatch = str_contains(strtolower((string) $definition->getLabel()), $searchLower);
        $descMatch = str_contains(strtolower((string) $definition->getDescription()), $searchLower);

        if (!$idMatch && !$labelMatch && !$descMatch) {
          continue;
        }
      }

      // No label: it says what the id says, and with every tool listed it
      // was a good part of the answer. The search still looks at it.
      $toolInfo = [
        'id' => $id,
        'category' => $toolCategory,
      ];

      if ($includeDescriptions) {
        $toolInfo['description'] = (string) $definition->getDescription();
      }

      $tools[] = $toolInfo;

      // Track categories.
      if (!isset($categories[$toolCategory])) {
        $categories[$toolCategory] = 0;
      }
      $categories[$toolCategory]++;
    }

    // Sort tools by category then by ID.
    usort($tools, function ($a, $b) {
      $catCmp = strcmp($a['category'], $b['category']);
      return $catCmp !== 0 ? $catCmp : strcmp($a['id'], $b['id']);
    });

    // Sort categories by count descending.
    arsort($categories);

    return [
      'success' => TRUE,
      'data' => [
        'total_tools' => count($tools),
        'categories' => $categories,
        'tools' => $tools,
        'hint' => $this->getUsageHint($category, $search),
      ],
    ];
  }

  /**
   * Get a usage hint based on the filter applied.
   */
  protected function getUsageHint(?string $category, ?string $search): string {
    if (!$category && !$search) {
      return 'Use category or search filters to narrow down results. Common categories: content, structure, users, menus, views, analysis.';
    }

    if ($category) {
      return "Showing tools in the '$category' category. These tools handle related operations.";
    }

    return "Showing tools matching '$search'. Use the tool ID to call the desired operation.";
  }

  /**
   * Resolve an MCP Tools category for a Tool API definition.
   */
  protected function getToolCategory(ToolDefinition $definition): string {
    $class = $definition->getClass();
    if (!is_string($class) || $class === '') {
      return 'other';
    }

    // The tool says it, through the base class: its constant is protected,
    // which a sibling class like this one cannot read (all but this one came
    // back as "other").
    if (is_subclass_of($class, McpToolsToolBase::class)) {
      return $class::getMcpCategory();
    }

    return 'other';
  }

}
