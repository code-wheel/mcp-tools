<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_config\Service;

use Drupal\Core\Config\StorageCopyTrait;
use Drupal\Core\Config\StorageInterface;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;

/**
 * Facade service for configuration management operations.
 *
 * Addresses config drift by tracking MCP-created configuration changes
 * and providing tools to export configuration.
 */
class ConfigManagementService {

  use StorageCopyTrait;

  public function __construct(
    protected StorageInterface $activeStorage,
    protected StorageInterface $syncStorage,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ConfigComparisonService $configComparisonService,
    protected McpChangeTracker $mcpChangeTracker,
    protected OperationPreviewService $operationPreviewService,
    protected ?StorageInterface $exportStorage = NULL,
  ) {}

  /**
   * Get configuration changes between active and sync storage.
   *
   * Lists config that differs from sync directory (what would be exported).
   *
   * @return array
   *   Result array with changes information.
   */
  public function getConfigChanges(): array {
    // What core's synchronize page asks to show the same (EntityAccess).
    if (($denied = EntityAccess::permissionDenied('synchronize configuration', 'compare the configuration with the sync directory')) !== NULL) {
      return $denied;
    }
    return $this->configComparisonService->getConfigChanges();
  }

  /**
   * Export configuration to sync directory.
   *
   * This runs the equivalent of drush config:export.
   *
   * @return array
   *   Result array with export information.
   */
  public function exportConfig(): array {
    // Drupal's own permission for this (EntityAccess): the export
    // overwrites the sync directory, which core writes only under "import
    // configuration" ("export configuration" is a download).
    if (($denied = EntityAccess::permissionDenied('import configuration', 'write the site\'s configuration into the sync directory')) !== NULL) {
      return $denied;
    }
    if (!$this->accessManager->canAdmin()) {
      return [
        'success' => FALSE,
        'error' => 'Admin scope required for configuration export.',
        'code' => 'INSUFFICIENT_SCOPE',
      ];
    }

    try {
      // First, get the changes that will be exported.
      // Read here for the export's own answer, not as the diff tool.
      $changesResult = $this->configComparisonService->getConfigChanges();
      if (!$changesResult['success']) {
        return $changesResult;
      }

      $changesBefore = $changesResult['data']['total_changes'];

      if ($changesBefore === 0) {
        return [
          'success' => TRUE,
          'data' => [
            'exported' => 0,
            'message' => 'No changes to export. Active configuration already matches sync directory.',
          ],
        ];
      }

      // What drush config:export writes: the export storage, with the site's
      // rules applied (config_exclude_modules, config_split, config_ignore),
      // every collection (translations too), and what is gone removed. The
      // raw active storage was copied, default collection only.
      $source = $this->exportStorage ?? $this->activeStorage;
      $exported = 0;
      $deleted = 0;
      foreach (array_merge([StorageInterface::DEFAULT_COLLECTION], $source->getAllCollectionNames()) as $collection) {
        $exported += count($source->createCollection($collection)->listAll());
      }
      foreach (array_merge([StorageInterface::DEFAULT_COLLECTION], $this->syncStorage->getAllCollectionNames()) as $collection) {
        $deleted += count(array_diff($this->syncStorage->createCollection($collection)->listAll(), $source->createCollection($collection)->listAll()));
      }
      // One that breaks is no export: the changes that wait for one stay
      // noted, and the answer says so (it said success until the audit
      // before 1.0.0).
      self::replaceStorageContents($source, $this->syncStorage);

      $this->auditLogger->logSuccess('export_config', 'config', 'all', [
        'exported' => $exported,
        'deleted' => $deleted,
        'changes_before' => $changesBefore,
      ]);

      // Clear MCP tracked changes since we've exported.
      $this->mcpChangeTracker->clearMcpChanges();

      return [
        'success' => TRUE,
        'data' => [
          'exported' => $exported,
          'deleted_from_sync' => $deleted,
          'changes_resolved' => $changesBefore,
          'message' => sprintf(
            'Configuration exported successfully. %d configs written, %d deleted from sync.',
            $exported,
            $deleted
          ),
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('export_config', 'config', 'all', ['error' => $e->getMessage()]);
      return [
        'success' => FALSE,
        'error' => 'Failed to export configuration: ' . $e->getMessage() . ' The sync directory may be written in part: look at it (git diff) before it is imported anywhere, and export again.',
      ];
    }
  }

  /**
   * What an export would do, for the person asked before it runs.
   *
   * It writes over and deletes files of the sync directory, and the tool's
   * "confirm" is set by the model that calls it (audit before 1.0.0).
   */
  public function whyAskToExport(): string {
    $what = 'The export writes the site\'s configuration over the files of the sync directory';
    // The export is refused without this permission: the question does not
    // tell what differs either.
    $changes = EntityAccess::permissionDenied('import configuration', 'export') === NULL ? $this->configComparisonService->getConfigChanges() : ['success' => FALSE];
    if (!$changes['success']) {
      return $what . '.';
    }
    $summary = $changes['data']['summary'];
    return $what . sprintf(': %d new, %d changed, %d deleted.', $summary['new_in_active'], $summary['modified'] + $summary['renamed'], $summary['deleted_from_active']);
  }

  /**
   * Get configuration changes made via MCP.
   *
   * Returns config entities that were created/modified via MCP tools,
   * tracked in state.
   *
   * @return array
   *   Result array with MCP change information.
   */
  public function getMcpChanges(): array {
    return $this->mcpChangeTracker->getMcpChanges();
  }

  /**
   * Get diff between active and sync configuration for a specific config.
   *
   * @param string $configName
   *   The configuration name to compare.
   *
   * @return array
   *   Result array with diff information.
   */
  public function getConfigDiff(string $configName): array {
    // What core's synchronize page asks to show the same (EntityAccess).
    if (($denied = EntityAccess::permissionDenied('synchronize configuration', 'compare the configuration with the sync directory')) !== NULL) {
      return $denied;
    }
    return $this->configComparisonService->getConfigDiff($configName);
  }

  /**
   * Preview what an operation would do without executing it.
   *
   * Dry-run mode: shows what an operation WOULD do without doing it.
   *
   * @param string $operation
   *   The operation type (e.g., 'export_config', 'create_content_type').
   * @param array $params
   *   Parameters for the operation.
   *
   * @return array
   *   Result array describing what would happen.
   */
  public function previewOperation(string $operation, array $params = []): array {
    return $this->operationPreviewService->previewOperation($operation, $params);
  }

  /**
   * Track a configuration change made via MCP.
   *
   * Called by other services to track what config was created/modified via MCP.
   *
   * @param string $configName
   *   The configuration name that was changed.
   * @param string $operation
   *   The operation type (create, update, delete).
   */
  public function trackChange(string $configName, string $operation): void {
    $this->mcpChangeTracker->trackChange($configName, $operation);
  }

}
