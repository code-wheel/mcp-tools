<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Database\Connection;

/**
 * Service for analyzing watchdog/dblog entries.
 */
class WatchdogAnalyzer {

  /**
   * Severity level constants matching Drupal's RfcLogLevel.
   */
  protected const SEVERITY_LABELS = [
    0 => 'emergency',
    1 => 'alert',
    2 => 'critical',
    3 => 'error',
    4 => 'warning',
    5 => 'notice',
    6 => 'info',
    7 => 'debug',
  ];

  /**
   * Max bytes allowed for serialized watchdog variables.
   *
   * Prevents memory exhaustion on crafted or corrupted watchdog rows.
   */
  private const MAX_SERIALIZED_VARIABLES_BYTES = 65536;

  public function __construct(
    protected Connection $database,
  ) {}

  /**
   * Get recent log entries.
   *
   * @param int $limit
   *   Maximum entries to return.
   * @param array $severities
   *   Filter by severity levels (0-7). Empty = all.
   * @param string|null $type
   *   Filter by log type (e.g., 'php', 'cron', 'user').
   *
   * @return array
   *   Array of log entries.
   */
  public function getRecentEntries(int $limit = 50, array $severities = [], ?string $type = NULL): array {
    if (!$this->database->schema()->tableExists('watchdog')) {
      return [
        'error' => 'Database logging (dblog) is not enabled.',
        'entries' => [],
      ];
    }

    $query = $this->database->select('watchdog', 'w')
      ->fields('w', ['wid', 'type', 'severity', 'message', 'variables', 'timestamp']);

    if (!empty($severities)) {
      $query->condition('severity', $severities, 'IN');
    }

    if ($type !== NULL) {
      $query->condition('type', $type);
    }

    // All that match, besides the ones shown: 100 entries read as all.
    $total = (int) (clone $query)->countQuery()->execute()->fetchField();
    $results = $query->orderBy('wid', 'DESC')->range(0, $limit)->execute()->fetchAll();
    $entries = [];

    foreach ($results as $row) {
      $entries[] = [
        'id' => $row->wid,
        'type' => $row->type,
        'severity' => self::SEVERITY_LABELS[$row->severity] ?? 'unknown',
        'severity_level' => (int) $row->severity,
        'message' => $this->formatMessage($row->message, $row->variables),
        'timestamp' => date('Y-m-d H:i:s', (int) $row->timestamp),
      ];
    }

    return [
      'total' => $total,
      'total_returned' => count($entries),
      'entries' => $entries,
    ];
  }

  /**
   * Get error summary grouped by type.
   *
   * @param int $hours
   *   Look back this many hours.
   *
   * @return array
   *   Summary of errors grouped by type.
   */
  public function getErrorSummary(int $hours = 24): array {
    if (!$this->database->schema()->tableExists('watchdog')) {
      return [
        'error' => 'Database logging (dblog) is not enabled.',
        'summary' => [],
      ];
    }

    $since = time() - ($hours * 3600);

    // Get counts by type and severity for errors/warnings/criticals.
    $query = $this->database->select('watchdog', 'w')
      ->fields('w', ['type', 'severity'])
    // Warning and above.
      ->condition('severity', 4, '<=')
      ->condition('timestamp', $since, '>=');

    $query->addExpression('COUNT(*)', 'count');
    $query->groupBy('w.type');
    $query->groupBy('w.severity');
    $query->orderBy('count', 'DESC');

    $results = $query->execute()->fetchAll();

    $summary = [];
    foreach ($results as $row) {
      $type = $row->type;
      if (!isset($summary[$type])) {
        $summary[$type] = [
          'type' => $type,
          'total' => 0,
          'by_severity' => [],
        ];
      }
      $severityLabel = self::SEVERITY_LABELS[$row->severity] ?? 'unknown';
      $summary[$type]['by_severity'][$severityLabel] = (int) $row->count;
      $summary[$type]['total'] += (int) $row->count;
    }

    // Sort by total descending.
    usort($summary, fn($a, $b) => $b['total'] - $a['total']);

    return [
      'period_hours' => $hours,
      'since' => date('Y-m-d H:i:s', (int) $since),
      'types' => array_values($summary),
      'total_issues' => array_sum(array_column($summary, 'total')),
    ];
  }

  /**
   * Get the most recent errors (severity <= error).
   *
   * @param int $limit
   *   Maximum entries.
   *
   * @return array
   *   Recent error entries.
   */
  public function getRecentErrors(int $limit = 20): array {
    // Severity 0-3 = emergency, alert, critical, error.
    return $this->getRecentEntries($limit, [0, 1, 2, 3]);
  }

  /**
   * Format a log message with variable substitution.
   *
   * @param string $message
   *   The message template.
   * @param string|null $variables
   *   Serialized variables.
   *
   * @return string
   *   Formatted message.
   */
  protected function formatMessage(string $message, ?string $variables): string {
    // Whatever way the text came together: a password sits in the message
    // itself, or in a placeholder with a plain name (audit before 1.0.0).
    return SecretRedactor::redactText($this->filledIn($message, $variables));
  }

  /**
   * The message with its variables filled in, secrets by name left out.
   */
  private function filledIn(string $message, ?string $variables): string {
    if (empty($variables)) {
      return $message;
    }

    // Bail out on unexpectedly large payloads to avoid memory exhaustion.
    if (strlen($variables) > self::MAX_SERIALIZED_VARIABLES_BYTES) {
      return $message;
    }

    try {
      $vars = @unserialize($variables, ['allowed_classes' => FALSE]);
      if (is_array($vars)) {
        // Strip HTML tags from variables for clean output. No backtrace,
        // no absolute paths, no secret: a model reads this, and it went
        // out with the site's file layout and whatever the exception held.
        $root = defined('DRUPAL_ROOT') ? DRUPAL_ROOT . '/' : NULL;
        $cleanVars = [];
        foreach ($vars as $placeholder => $value) {
          if (is_object($value)) {
            $value = self::objectText($value);
          }
          if ($placeholder === '@backtrace_string') {
            $value = '';
          }
          elseif (SecretRedactor::isSensitiveKey(ltrim((string) $placeholder, '@%:'))) {
            $value = SecretRedactor::REDACTED;
          }
          elseif (is_string($value)) {
            $value = strip_tags($value);
            if ($root !== NULL) {
              $value = str_replace($root, '', $value);
            }
          }
          elseif (!is_scalar($value)) {
            // An array: strtr() takes none.
            $value = '';
          }
          $cleanVars[$placeholder] = $value;
        }
        return trim(strtr($message, $cleanVars));
      }
    }
    catch (\Throwable) {
      // Return the raw message if the variables cannot be used.
    }

    return $message;
  }

  /**
   * The text of a logged object, read back with no class allowed.
   *
   * Modules log a TranslatableMarkup as a placeholder value. It comes back
   * as __PHP_Incomplete_Class, which strtr() cannot take, with its text and
   * arguments in protected properties. Any other object gives ''.
   */
  protected static function objectText(object $value): string {
    $props = (array) $value;
    $text = $props["\0*\0string"] ?? NULL;
    if (!is_string($text)) {
      return '';
    }
    $args = [];
    foreach ((array) ($props["\0*\0arguments"] ?? []) as $key => $arg) {
      $args[$key] = match (TRUE) {
        SecretRedactor::isSensitiveKey(ltrim((string) $key, '@%:')) => SecretRedactor::REDACTED,
        is_scalar($arg) => (string) $arg,
        default => '',
      };
    }
    return strtr($text, $args);
  }

}
