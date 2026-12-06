<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Plugin\tool\Tool;

use Drupal\mcp_tools\Service\FileSystemService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;

/**
 * Tool plugin implementation.
 */
#[Tool(
  id: 'mcp_tools_get_files',
  label: new TranslatableMarkup('Get Files'),
  description: new TranslatableMarkup('Get managed files with summary and MIME type breakdown.'),
  operation: ToolOperation::Read,
  input_definitions: [
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Maximum files to return. Max 100.'),
      required: FALSE,
      default_value: 50,
    ),
  ],
  output_definitions: [
    'total_files' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Total Managed Files'),
      description: new TranslatableMarkup('Total number of files in Drupal file management.'),
    ),
    'returned' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Files Returned'),
      description: new TranslatableMarkup('Number of files in this response (up to limit).'),
    ),
    'by_mime_type' => new OutputDefinition(
      data_type: 'map',
      label: new TranslatableMarkup('Files by MIME Type'),
      description: new TranslatableMarkup('File counts grouped by MIME type (e.g., image/jpeg, application/pdf).'),
    ),
    'not_shown' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Not shown'),
      description: new TranslatableMarkup('Files among these that this user may not see, such as private files: counted, not listed.'),
    ),
    'files' => new OutputDefinition(
      data_type: 'list',
      label: new TranslatableMarkup('File List'),
      description: new TranslatableMarkup('Array of files with fid, filename, uri, mime, size (bytes), status, and created. Use fid for media references.'),
    ),
  ],
)]
class GetFiles extends McpToolsToolBase {

  protected const MCP_CATEGORY = 'content';


  /**
   * The file system.
   *
   * @var \Drupal\mcp_tools\Service\FileSystemService
   */
  protected FileSystemService $fileSystem;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->fileSystem = $container->get('mcp_tools.file_system');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function executeLegacy(array $input): array {
    if (!$this->fileSystem->hasManagedFiles()) {
      return ['success' => FALSE, 'error' => 'This site has no managed files: the File module is not enabled.'];
    }
    $limit = min($input['limit'] ?? 50, 100);

    return [
      'success' => TRUE,
      'data' => $this->fileSystem->getFilesSummary($limit),
    ];
  }

}
