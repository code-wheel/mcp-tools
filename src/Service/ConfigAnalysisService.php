<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Config\StorageComparer;

/**
 * Service for analyzing configuration.
 */
class ConfigAnalysisService {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StorageInterface $activeStorage,
    protected StorageInterface $syncStorage,
  ) {}

  /**
   * Get configuration sync status.
   *
   * @return array
   *   Configuration sync status data.
   */
  public function getConfigStatus(): array {
    try {
      $storageComparer = new StorageComparer(
        $this->syncStorage,
        $this->activeStorage
      );

      $hasChanges = $storageComparer->createChangelist()->hasChanges();
      $changelist = [];

      if ($hasChanges) {
        foreach ($storageComparer->getAllCollectionNames() as $collection) {
          foreach (['create', 'update', 'delete', 'rename'] as $op) {
            $changes = $storageComparer->getChangelist($op, $collection);
            if (!empty($changes)) {
              foreach ($changes as $name) {
                $changelist[] = [
                  'name' => $name,
                  'operation' => $op,
                  'collection' => $collection,
                ];
              }
            }
          }
        }
      }

      return [
        'has_changes' => $hasChanges,
        'total_changes' => count($changelist),
        'changes' => $changelist,
        'sync_directory_exists' => !empty($this->syncStorage->listAll()),
      ];
    }
    catch (\Exception $e) {
      // Not "no changes": nothing was compared.
      return [
        'error' => 'Unable to compare configuration: ' . $e->getMessage(),
      ];
    }
  }

  /**
   * Get a specific configuration object.
   *
   * @param string $name
   *   Configuration name (e.g., 'system.site').
   *
   * @return array
   *   Configuration data.
   */
  public function getConfig(string $name): array {
    $config = $this->configFactory->get($name);

    if ($config->isNew()) {
      return [
        'error' => "Configuration '$name' does not exist.",
      ];
    }

    $data = $config->getRawData();
    // settings.php (or a module) can set a value the site uses instead of
    // the stored one. The keys are named; their values are not given, as
    // settings.php often holds secrets.
    $overridden = self::changedKeys($data, (array) $config->get());

    // SECURITY: Avoid leaking secrets by default.
    // Allow full output only when explicitly enabled in settings.
    $settings = $this->configFactory->get('mcp_tools.settings');
    $includeSensitive = (bool) ($settings->get('output.include_sensitive') ?? FALSE);
    if (!$includeSensitive) {
      $data = $this->sanitizeConfigData($data);
    }

    $result = [
      'name' => $name,
      'data' => $data,
    ];
    if ($overridden !== []) {
      $result['overridden'] = $overridden;
      $result['message'] = 'settings.php or a module overrides ' . implode(', ', $overridden) . ': the site uses other values for these keys than the stored ones given here.';
    }
    return $result;
  }

  /**
   * The dotted keys whose values differ between two config arrays.
   */
  private static function changedKeys(array $stored, array $used, string $prefix = ''): array {
    $keys = [];
    foreach (array_unique(array_merge(array_keys($stored), array_keys($used))) as $key) {
      $a = $stored[$key] ?? NULL;
      $b = $used[$key] ?? NULL;
      if (is_array($a) && is_array($b)) {
        $keys = array_merge($keys, self::changedKeys($a, $b, $prefix . $key . '.'));
      }
      elseif ($a !== $b || array_key_exists($key, $stored) !== array_key_exists($key, $used)) {
        $keys[] = $prefix . $key;
      }
    }
    return $keys;
  }

  /**
   * Redact sensitive keys from configuration arrays.
   *
   * @param array $data
   *   Raw configuration data.
   *
   * @return array
   *   Sanitized configuration data.
   */
  protected function sanitizeConfigData(array $data): array {
    return SecretRedactor::redact($data);
  }

  /**
   * List all configuration names.
   *
   * @param string|null $prefix
   *   Optional prefix filter (e.g., 'system.' or 'node.type.').
   *
   * @return array
   *   List of configuration names.
   */
  public function listConfig(?string $prefix = NULL): array {
    $names = $this->activeStorage->listAll($prefix ?? '');

    return [
      'prefix' => $prefix,
      'total' => count($names),
      'names' => $names,
    ];
  }

  /**
   * Get configuration overrides.
   *
   * @return array
   *   List of overridden configuration.
   */
  public function getOverrides(): array {
    $overrides = [];

    // Check common configuration that might be overridden.
    $configsToCheck = [
      'system.site',
      'system.performance',
      'system.logging',
      'system.mail',
    ];

    foreach ($configsToCheck as $name) {
      $config = $this->configFactory->get($name);
      if ($config->hasOverrides()) {
        $overrides[] = [
          'name' => $name,
          'has_overrides' => TRUE,
        ];
      }
    }

    return [
      'total_checked' => count($configsToCheck),
      'overridden_count' => count($overrides),
      'overridden' => $overrides,
      'note' => 'Only common configurations are checked. Use $settings or $config overrides in settings.php.',
    ];
  }

}
