<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ultimate_cron\Service;

use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Service for Ultimate Cron job management operations.
 */
class UltimateCronService {

  /**
   * The ultimate_cron_job entity storage.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface
   */
  protected $jobStorage;

  /**
   * Constructs an UltimateCronService object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
  ) {
    $this->jobStorage = $entityTypeManager->getStorage('ultimate_cron_job');
  }

  /**
   * List all Ultimate Cron jobs with status.
   *
   * @return array
   *   Result array with list of jobs.
   */
  public function listJobs(): array {
    try {
      $jobs = $this->jobStorage->loadMultiple();
      $jobList = [];

      foreach ($jobs as $job) {
        /** @var \Drupal\ultimate_cron\Entity\CronJob $job */
        $jobList[] = $this->formatJobSummary($job);
      }

      // Sort by ID.
      usort($jobList, fn($a, $b) => strcmp($a['id'], $b['id']));

      return [
        'success' => TRUE,
        'data' => [
          'jobs' => $jobList,
          'count' => count($jobList),
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to list Ultimate Cron jobs: ' . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Get details of a specific Ultimate Cron job.
   *
   * @param string $id
   *   The job ID.
   *
   * @return array
   *   Result array with job details.
   */
  public function getJob(string $id): array {
    try {
      $job = $this->jobStorage->load($id);

      if (!$job) {
        return [
          'success' => FALSE,
          'error' => "Ultimate Cron job '$id' not found.",
          'code' => 'NOT_FOUND',
        ];
      }

      /** @var \Drupal\ultimate_cron\Entity\CronJob $job */
      return [
        'success' => TRUE,
        'data' => $this->formatJobDetails($job),
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => 'Failed to get job details: ' . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Run a specific Ultimate Cron job immediately.
   *
   * @param string $id
   *   The job ID.
   *
   * @return array
   *   Result array.
   */
  public function runJob(string $id): array {
    try {
      $job = $this->jobStorage->load($id);

      if (!$job) {
        return [
          'success' => FALSE,
          'error' => "Ultimate Cron job '$id' not found.",
          'code' => 'NOT_FOUND',
        ];
      }
      // Drupal's access, as on the site itself (EntityAccess).
      if (($denied = EntityAccess::permissionDenied('run cron jobs', 'run a cron job')) !== NULL) {
        return $denied;
      }

      /** @var \Drupal\ultimate_cron\Entity\CronJob $job */
      if (!$job->status()) {
        return [
          'success' => FALSE,
          'error' => "Job '$id' is disabled. Enable it first before running.",
          'code' => 'JOB_DISABLED',
        ];
      }

      $startTime = microtime(TRUE);

      // Check if job is already running.
      if ($job->isLocked()) {
        return [
          'success' => FALSE,
          'error' => "Job '$id' is currently locked/running.",
          'code' => 'JOB_LOCKED',
        ];
      }

      // Run the job. Ultimate Cron catches what the job throws, logs it and
      // answers FALSE, as it does when it cannot get the lock: the tool
      // said "executed successfully" either way.
      $ran = $job->run();

      $endTime = microtime(TRUE);
      $duration = round($endTime - $startTime, 2);
      if ($ran === FALSE) {
        // What the log says is for who may read the logs.
        $entry = method_exists($job, 'loadLatestLogEntry') && EntityAccess::permissionDenied('administer ultimate cron', 'read the logs of cron jobs') === NULL ? $job->loadLatestLogEntry() : NULL;
        $why = $entry !== NULL && isset($entry->message) ? strip_tags((string) $entry->message) : '';
        return [
          'success' => FALSE,
          'error' => "Job '$id' did not run through" . ($why !== '' ? ": $why" : ': it could not get its lock, or it failed (see mcp_ultimate_cron_logs).'),
          'code' => 'EXECUTION_FAILED',
        ];
      }

      return [
        'success' => TRUE,
        'message' => "Job '$id' executed successfully.",
        'data' => [
          'id' => $id,
          'title' => $job->label(),
          'duration_seconds' => $duration,
          'executed_at' => date('Y-m-d H:i:s'),
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to run job '$id': " . $e->getMessage(),
        'code' => 'EXECUTION_ERROR',
      ];
    }
  }

  /**
   * Enable an Ultimate Cron job.
   *
   * @param string $id
   *   The job ID.
   *
   * @return array
   *   Result array.
   */
  public function enableJob(string $id): array {
    try {
      $job = $this->jobStorage->load($id);

      if (!$job) {
        return [
          'success' => FALSE,
          'error' => "Ultimate Cron job '$id' not found.",
          'code' => 'NOT_FOUND',
        ];
      }
      // Drupal's access, as on the site itself (EntityAccess).
      if (($denied = EntityAccess::denied($job, 'update')) !== NULL) {
        return $denied;
      }

      /** @var \Drupal\ultimate_cron\Entity\CronJob $job */
      if ($job->status()) {
        return [
          'success' => TRUE,
          'message' => "Job '$id' is already enabled.",
          'data' => [
            'id' => $id,
            'title' => $job->label(),
            'status' => 'enabled',
            'changed' => FALSE,
          ],
        ];
      }

      $job->enable();
      $job->save();

      return [
        'success' => TRUE,
        'message' => "Job '$id' has been enabled.",
        'data' => [
          'id' => $id,
          'title' => $job->label(),
          'status' => 'enabled',
          'changed' => TRUE,
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to enable job '$id': " . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Disable an Ultimate Cron job.
   *
   * @param string $id
   *   The job ID.
   *
   * @return array
   *   Result array.
   */
  public function disableJob(string $id): array {
    try {
      $job = $this->jobStorage->load($id);

      if (!$job) {
        return [
          'success' => FALSE,
          'error' => "Ultimate Cron job '$id' not found.",
          'code' => 'NOT_FOUND',
        ];
      }
      // Drupal's access, as on the site itself (EntityAccess).
      if (($denied = EntityAccess::denied($job, 'update')) !== NULL) {
        return $denied;
      }

      /** @var \Drupal\ultimate_cron\Entity\CronJob $job */
      if (!$job->status()) {
        return [
          'success' => TRUE,
          'message' => "Job '$id' is already disabled.",
          'data' => [
            'id' => $id,
            'title' => $job->label(),
            'status' => 'disabled',
            'changed' => FALSE,
          ],
        ];
      }

      $job->disable();
      $job->save();

      return [
        'success' => TRUE,
        'message' => "Job '$id' has been disabled.",
        'data' => [
          'id' => $id,
          'title' => $job->label(),
          'status' => 'disabled',
          'changed' => TRUE,
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to disable job '$id': " . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Get recent logs for an Ultimate Cron job.
   *
   * @param string $id
   *   The job ID.
   * @param int $limit
   *   Maximum number of log entries to return.
   *
   * @return array
   *   Result array with log entries.
   */
  public function getJobLogs(string $id, int $limit = 50): array {
    try {
      // What Ultimate Cron's own logs page asks (EntityAccess).
      if (($denied = EntityAccess::permissionDenied('administer ultimate cron', 'read the logs of cron jobs')) !== NULL) {
        return $denied;
      }
      $job = $this->jobStorage->load($id);

      if (!$job) {
        return [
          'success' => FALSE,
          'error' => "Ultimate Cron job '$id' not found.",
          'code' => 'NOT_FOUND',
        ];
      }

      /** @var \Drupal\ultimate_cron\Entity\CronJob $job */
      $logs = [];
      $limit = max(1, min($limit, 500));

      // Through the job's own logger: the database logger's table was read
      // here, and a job set to Ultimate Cron's cache logger had runs the
      // answer did not have. -1 is ULTIMATE_CRON_LOG_TYPE_ALL.
      $logEntries = method_exists($job, 'getLogEntries')
        ? $job->getLogEntries(defined('ULTIMATE_CRON_LOG_TYPE_ALL') ? ULTIMATE_CRON_LOG_TYPE_ALL : -1, $limit)
        : [];

      foreach ($logEntries as $entry) {
        $logs[] = [
          'lid' => $entry->lid,
          'start_time' => $entry->start_time ? date('Y-m-d H:i:s', (int) (int) $entry->start_time) : NULL,
          'end_time' => $entry->end_time ? date('Y-m-d H:i:s', (int) (int) $entry->end_time) : NULL,
          'duration' => ($entry->start_time && $entry->end_time)
            ? round((float) $entry->end_time - (float) $entry->start_time, 2)
            : NULL,
          'init_message' => $entry->init_message ?? '',
          'message' => $entry->message ?? '',
          'severity' => $this->getSeverityLabel((int) ($entry->severity ?? 6)),
          'severity_code' => (int) ($entry->severity ?? 6),
        ];
      }

      return [
        'success' => TRUE,
        'data' => [
          'job_id' => $id,
          'job_title' => $job->label(),
          'logs' => $logs,
          'count' => count($logs),
          'limit' => $limit,
        ],
      ];
    }
    catch (\Exception $e) {
      return [
        'success' => FALSE,
        'error' => "Failed to get logs for job '$id': " . $e->getMessage(),
        'code' => 'INTERNAL_ERROR',
      ];
    }
  }

  /**
   * Format job summary for list view.
   *
   * @param \Drupal\ultimate_cron\Entity\CronJob $job
   *   The cron job entity.
   *
   * @return array
   *   Formatted job summary.
   */
  protected function formatJobSummary($job): array {
    $lastRun = $this->getLastRunInfo($job->id());

    return [
      'id' => $job->id(),
      'title' => $job->label(),
      'module' => $job->getModule(),
      'status' => $job->status() ? 'enabled' : 'disabled',
      'is_locked' => $job->isLocked(),
      'last_run' => $lastRun['start_time'] ?? NULL,
      'last_duration' => $lastRun['duration'] ?? NULL,
      'last_status' => $lastRun['severity'] ?? NULL,
    ];
  }

  /**
   * Format detailed job information.
   *
   * @param \Drupal\ultimate_cron\Entity\CronJob $job
   *   The cron job entity.
   *
   * @return array
   *   Formatted job details.
   */
  protected function formatJobDetails($job): array {
    $lastRun = $this->getLastRunInfo($job->id());
    $schedulerPlugin = $job->getPlugin('scheduler');
    $launcherPlugin = $job->getPlugin('launcher');

    $details = [
      'id' => $job->id(),
      'title' => $job->label(),
      'module' => $job->getModule(),
      'callback' => $job->getCallback(),
      'status' => $job->status() ? 'enabled' : 'disabled',
      'is_locked' => $job->isLocked(),
      'scheduler' => [
        'id' => $schedulerPlugin ? $schedulerPlugin->getPluginId() : NULL,
      ],
      'launcher' => [
        'id' => $launcherPlugin ? $launcherPlugin->getPluginId() : NULL,
      ],
      'last_run' => $lastRun,
    ];

    // Get the scheduler configuration if available.
    $configuration = $job->get('scheduler');
    if ($configuration && isset($configuration['configuration'])) {
      $details['scheduler']['configuration'] = $configuration['configuration'];
    }

    return $details;
  }

  /**
   * Get last run information for a job.
   *
   * @param string $jobId
   *   The job ID.
   *
   * @return array
   *   Last run information.
   */
  protected function getLastRunInfo(string $jobId): array {
    // A job's log, its last run among it, is for "administer ultimate
    // cron", as Ultimate Cron's own pages (EntityAccess). The list and a
    // job's details gave the newest message to anyone with the read scope.
    if (EntityAccess::permissionDenied('administer ultimate cron', 'read the logs of cron jobs') !== NULL) {
      return [];
    }
    try {
      $entry = $this->database->select('ultimate_cron_log', 'ucl')
        ->fields('ucl')
        ->condition('name', $jobId)
        ->orderBy('start_time', 'DESC')
        ->range(0, 1)
        ->execute()
        ->fetchObject();

      if ($entry) {
        return [
          'lid' => $entry->lid,
          'start_time' => $entry->start_time ? date('Y-m-d H:i:s', (int) (int) $entry->start_time) : NULL,
          'end_time' => $entry->end_time ? date('Y-m-d H:i:s', (int) (int) $entry->end_time) : NULL,
          'duration' => ($entry->start_time && $entry->end_time)
            ? round((float) $entry->end_time - (float) $entry->start_time, 2)
            : NULL,
          'message' => $entry->message ?? '',
          'severity' => $this->getSeverityLabel((int) ($entry->severity ?? 6)),
          'severity_code' => (int) ($entry->severity ?? 6),
        ];
      }
    }
    catch (\Exception $e) {
      // Log table might not exist or other error.
    }

    return [];
  }

  /**
   * Get severity label from severity code.
   *
   * @param int $severity
   *   The severity code (0-7, RFC 5424).
   *
   * @return string
   *   Human-readable severity label.
   */
  protected function getSeverityLabel(int $severity): string {
    $labels = [
      0 => 'emergency',
      1 => 'alert',
      2 => 'critical',
      3 => 'error',
      4 => 'warning',
      5 => 'notice',
      6 => 'info',
      7 => 'debug',
    ];

    return $labels[$severity] ?? 'unknown';
  }

}
