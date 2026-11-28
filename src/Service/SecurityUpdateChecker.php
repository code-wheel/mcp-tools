<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\State\StateInterface;

/**
 * Service for checking security updates.
 */
class SecurityUpdateChecker {

  /**
   * Update status constants from update module.
   */
  protected const STATUS_LABELS = [
  // UPDATE_NOT_SECURE.
    1 => 'not_secure',
  // UPDATE_REVOKED.
    2 => 'revoked',
  // UPDATE_NOT_SUPPORTED.
    3 => 'not_supported',
  // UPDATE_NOT_CURRENT.
    4 => 'not_current',
  // UPDATE_CURRENT.
    5 => 'current',
  // UPDATE_NOT_CHECKED.
    -1 => 'not_checked',
  // UPDATE_UNKNOWN.
    -2 => 'unknown',
  // UPDATE_NOT_FETCHED.
    -3 => 'not_fetched',
  // UPDATE_FETCH_PENDING.
    -4 => 'fetch_pending',
  // UPDATE_NOT_FETCHED.
    -3 => 'not_fetched',
  // UPDATE_FETCH_PENDING.
    -4 => 'fetch_pending',
  ];

  /**
   * Constructs the checker.
   *
   * @param \Drupal\Core\State\StateInterface|null $state
   *   The state, for when Drupal last looked.
   * @param object|null $updateManager
   *   The update manager. From Drupal 11.5 it has getAvailable() and
   *   calculateProjectData(); the functions of the same work are deprecated
   *   there and removed from Drupal 13.
   */
  public function __construct(
    protected ?StateInterface $state = NULL,
    protected ?object $updateManager = NULL,
  ) {}

  /**
   * The releases Drupal knows of, fetched again.
   */
  private function available(): array|false {
    if ($this->updateManager !== NULL && method_exists($this->updateManager, 'getAvailable')) {
      return $this->updateManager->getAvailable(TRUE);
    }
    return update_get_available(TRUE);
  }

  /**
   * The installed projects with their update status.
   */
  private function projectData(array $available): array {
    if ($this->updateManager !== NULL && method_exists($this->updateManager, 'calculateProjectData')) {
      return $this->updateManager->calculateProjectData($available);
    }
    return update_calculate_project_data($available);
  }

  /**
   * Get all available updates.
   *
   * @param bool $securityOnly
   *   If TRUE, only return security updates.
   *
   * @return array
   *   Array of available updates.
   */
  public function getAvailableUpdates(bool $securityOnly = FALSE): array {
    // Refresh update data if needed.
    if ($available = $this->available()) {
      $projectData = $this->projectData($available);
    }
    else {
      return [
        'error' => 'Unable to fetch update information. Check update module configuration.',
        'updates' => [],
      ];
    }

    $updates = [];
    // A project Drupal could not check is not a project without issues:
    // "no security issues" also meant "could not look".
    $unchecked = [];
    foreach ($projectData as $name => $project) {
      $status = $project['status'] ?? -2;
      $statusLabel = self::STATUS_LABELS[$status] ?? 'unknown';
      if ($status < 0) {
        $unchecked[] = $name;
        continue;
      }

      // Skip if current and we're looking for updates.
      if ($status === 5) {
        continue;
      }

      // not_secure, revoked, not_supported.
      $isSecurity = in_array($status, [1, 2, 3]);

      // Filter to security only if requested.
      if ($securityOnly && !$isSecurity) {
        continue;
      }

      $updates[] = [
        'name' => $name,
        'label' => $project['info']['name'] ?? $name,
        'current_version' => $project['existing_version'] ?? 'Unknown',
        'recommended_version' => $project['recommended'] ?? NULL,
        'latest_version' => $project['latest_version'] ?? NULL,
        'status' => $statusLabel,
        'is_security_update' => $isSecurity,
        'project_type' => $project['project_type'] ?? 'module',
        'link' => $project['link'] ?? NULL,
      ];
    }

    // Sort: security updates first, then by name.
    usort($updates, function ($a, $b) {
      if ($a['is_security_update'] !== $b['is_security_update']) {
        return $b['is_security_update'] ? 1 : -1;
      }
      return strcmp($a['name'], $b['name']);
    });

    $securityCount = count(array_filter($updates, fn($u) => $u['is_security_update']));

    $lastCheck = (int) ($this->state?->get('update.last_check', 0) ?? 0);
    return [
      'total_updates' => count($updates),
      'security_updates' => $securityCount,
      'has_security_issues' => $securityCount > 0,
      'complete' => $unchecked === [],
      'not_checked' => $unchecked,
      'last_checked' => $lastCheck ? date('c', $lastCheck) : NULL,
      'note' => $unchecked === [] ? NULL : sprintf('%d of %d projects could not be checked (%s): for them this says nothing. Run the update check again (drush update:status, or the Available updates page).', count($unchecked), count($projectData), implode(', ', array_slice($unchecked, 0, 10))),
      'updates' => $updates,
    ];
  }

  /**
   * Get security updates only.
   *
   * @return array
   *   Array of security updates.
   */
  public function getSecurityUpdates(): array {
    return $this->getAvailableUpdates(TRUE);
  }

  /**
   * Check Drupal core status specifically.
   *
   * @return array
   *   Core update status.
   */
  public function getCoreStatus(): array {
    $available = $this->available();
    if (!$available || !isset($available['drupal'])) {
      return [
        'error' => 'Unable to fetch Drupal core update information.',
      ];
    }

    $projectData = $this->projectData($available);
    $core = $projectData['drupal'] ?? NULL;

    if (!$core) {
      return [
        'error' => 'Drupal core project data not available.',
      ];
    }

    $status = $core['status'] ?? -2;
    $isSecurity = in_array($status, [1, 2, 3]);

    return [
      'current_version' => \Drupal::VERSION,
      'recommended_version' => $core['recommended'] ?? NULL,
      'latest_version' => $core['latest_version'] ?? NULL,
      'status' => self::STATUS_LABELS[$status] ?? 'unknown',
      'is_security_update' => $isSecurity,
      'security_updates_available' => !empty($core['security updates']),
      'release_link' => $core['releases'][$core['recommended']]['release_link'] ?? NULL,
    ];
  }

}
