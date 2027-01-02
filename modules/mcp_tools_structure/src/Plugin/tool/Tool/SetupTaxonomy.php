<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_structure\Plugin\tool\Tool;

use Drupal\mcp_tools_structure\Service\TaxonomyManagementService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Create a vocabulary with terms in one operation.
 */
#[Tool(
  id: 'mcp_structure_setup_taxonomy',
  label: new TranslatableMarkup('Setup Taxonomy'),
  description: new TranslatableMarkup('Create a vocabulary with initial terms in a single operation. Reduces round-trips compared to calling mcp_structure_create_vocabulary + mcp_structure_create_terms separately. Supports hierarchical terms.'),
  operation: ToolOperation::Write,
  input_definitions: [
    'id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Vocabulary ID'),
      description: new TranslatableMarkup('Machine name for the vocabulary (e.g., "categories", "tags"). Lowercase letters, numbers, underscores only.'),
      required: TRUE,
    ),
    'label' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Human-readable name (e.g., "Categories", "Tags").'),
      required: TRUE,
    ),
    'description' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('Description of the vocabulary.'),
      required: FALSE,
    ),
    'terms' => new InputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Terms'),
      description: new TranslatableMarkup('Array of terms to create. Can be simple strings ["Term1", "Term2"] or objects with hierarchy [{"name": "Parent", "description": "...", "weight": 1}, {"name": "Child", "parent": "Parent"}]. For hierarchical terms, use "parent" to specify the parent term name.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'vocabulary' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Vocabulary'),
      description: new TranslatableMarkup('Machine name of the created vocabulary.'),
    ),
    'label' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Label'),
      description: new TranslatableMarkup('Human-readable name of the vocabulary.'),
    ),
    'terms_created' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('Terms Created'),
      description: new TranslatableMarkup('List of terms that were created with their IDs.'),
    ),
    'term_count' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Term Count'),
      description: new TranslatableMarkup('Number of terms created.'),
    ),
    'admin_path' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Admin Path'),
      description: new TranslatableMarkup('Path to manage the vocabulary in admin UI.'),
    ),
    'message' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Result Message'),
      description: new TranslatableMarkup('Summary of what was created.'),
    ),
  ],
)]
class SetupTaxonomy extends McpToolsToolBase {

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
    $id = $input['id'] ?? '';
    $label = $input['label'] ?? '';
    $description = $input['description'] ?? '';
    $terms = $input['terms'] ?? [];

    if (empty($id)) {
      return ['success' => FALSE, 'error' => 'Vocabulary ID is required.'];
    }

    if (empty($label)) {
      return ['success' => FALSE, 'error' => 'Label is required.'];
    }

    // A parent has to be one of these terms: the vocabulary is new. One
    // that is not was left out while the call said success.
    $names = [];
    foreach ($terms as $term) {
      $names[] = is_string($term) ? $term : (string) ($term['name'] ?? '');
    }
    foreach ($terms as $term) {
      if (is_array($term) && !empty($term['parent']) && !in_array((string) $term['parent'], $names, TRUE)) {
        $child = (string) ($term['name'] ?? '');
        return [
          'success' => FALSE,
          'error' => "The parent '{$term['parent']}' of '$child' is not one of the terms given (" . implode(', ', array_filter($names)) . '). Name one of them, or leave parent out. Nothing was made.',
        ];
      }
    }

    // What would be saved wrong, or left out, is refused before anything.
    foreach ($terms as $term) {
      if (!is_array($term)) {
        continue;
      }
      $weight = $term['weight'] ?? 0;
      if (!is_string($term['description'] ?? '') || filter_var($weight, FILTER_VALIDATE_INT) === FALSE) {
        return [
          'success' => FALSE,
          'error' => "A term's description is text and its weight a whole number. Nothing was made.",
        ];
      }
    }

    // Step 1: Create the vocabulary.
    $vocabResult = $this->taxonomyService->createVocabulary($id, $label, $description);
    if (!($vocabResult['success'] ?? FALSE)) {
      return $vocabResult;
    }

    $termsCreated = [];
    $termNameToId = [];
    $problems = [];

    if (!empty($terms)) {
      // Step 2: Create terms (handle hierarchy).
      // First pass: create all terms without hierarchy.
      foreach ($terms as $term) {
        $termName = is_string($term) ? $term : ($term['name'] ?? '');
        if (empty($termName)) {
          continue;
        }

        $options = is_array($term) ? array_intersect_key($term, array_flip(['description', 'weight'])) : [];
        $termResult = $this->taxonomyService->createTerm($id, $termName, $options);
        if ($termResult['success'] ?? FALSE) {
          $tid = $termResult['data']['tid'] ?? $termResult['tid'] ?? NULL;
          $termsCreated[] = ['name' => $termName, 'tid' => $tid];
          $termNameToId[$termName] = $tid;
        }
        else {
          $problems[] = "'$termName' was not made: " . ($termResult['error'] ?? 'unknown error');
        }
      }

      // Second pass: update hierarchy for terms with parents.
      foreach ($terms as $term) {
        if (!is_array($term) || empty($term['parent'])) {
          continue;
        }

        $termName = $term['name'] ?? '';
        $parentName = $term['parent'];

        if (isset($termNameToId[$termName]) && isset($termNameToId[$parentName])) {
          // Update the term's parent.
          // Entity ids come back as strings.
          $error = $this->updateTermParent((int) $termNameToId[$termName], (int) $termNameToId[$parentName]);
          if ($error !== NULL) {
            $problems[] = "'$termName' is not under '$parentName': $error";
          }
        }
      }
    }

    $termCount = count($termsCreated);
    $message = "Created vocabulary '$label' ($id)";
    if ($termCount > 0) {
      $message .= " with $termCount terms.";
    }
    else {
      $message .= ".";
    }
    if ($problems !== []) {
      $message .= ' ' . implode(' ', $problems);
    }

    return [
      'success' => TRUE,
      'data' => [
        'vocabulary' => $id,
        'label' => $label,
        'terms_created' => $termsCreated,
        'term_count' => $termCount,
        'admin_path' => "/admin/structure/taxonomy/manage/$id/overview",
        'message' => $message,
      ],
    ];
  }

  /**
   * Update a term's parent.
   *
   * Through the service, as the term tool: access, the write limit and an
   * audit line.
   *
   * @return string|null
   *   Why it failed, or NULL.
   */
  protected function updateTermParent(int $tid, int $parentTid): ?string {
    $result = $this->taxonomyService->updateTerm($tid, ['parent' => $parentTid]);
    return ($result['success'] ?? FALSE) ? NULL : (string) ($result['error'] ?? 'unknown error');
  }

}
