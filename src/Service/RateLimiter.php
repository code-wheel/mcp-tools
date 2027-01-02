<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use CodeWheel\McpErrorCodes\ErrorCode;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Service for rate limiting MCP write operations.
 *
 * Provides configurable rate limiting to prevent abuse:
 * - Per-minute limits
 * - Per-hour limits
 * - Per-operation type limits.
 */
class RateLimiter implements RateLimiterInterface {

  /**
   * Default rate limits.
   */
  protected const DEFAULT_LIMITS = [
    'max_writes_per_minute' => 30,
    'max_writes_per_hour' => 500,
    'max_deletes_per_hour' => 50,
    'max_structure_changes_per_hour' => 100,
  ];

  /**
   * State keys prefix.
   */
  protected const STATE_PREFIX = 'mcp_tools.rate_limit.';

  /**
   * State keys prefix for read operation limits.
   */
  protected const READ_STATE_PREFIX = 'mcp_tools.read_rate_limit.';

  /**
   * The answer when another call of the client holds the lock.
   */
  protected const BUSY = [
    'allowed' => FALSE,
    'error' => 'Rate limit: another call of this client is being counted. Try again in a second.',
    'retry_after' => 1,
    'code' => ErrorCode::RATE_LIMIT_EXCEEDED,
  ];

  /**
   * What this process counted, per counter: its window and how many.
   *
   * @var array<string, array{window: int, count: int}>
   */
  protected array $counted = [];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected RequestStack $requestStack,
    protected ?PrivateKey $privateKey = NULL,
    protected ?LockBackendInterface $lock = NULL,
    protected ?KeyValueFactoryInterface $keyValue = NULL,
    protected ?AccountInterface $currentUser = NULL,
  ) {}

  /**
   * Counts one refusal line of this client, and says how many this minute.
   *
   * A refused call costs a client nothing, so the audit log caps the lines
   * it writes for them (AuditLogger::logRefusal()). Counted always, also
   * with rate limiting off: this is about the log, not about the calls.
   *
   * @return int
   *   The lines of this client in this minute, this one included.
   */
  public function countRefusalLine(): int {
    $clientId = $this->getClientIdentifier();
    $stateKey = self::STATE_PREFIX . "$clientId.refusal_lines.minute";
    $now = time();
    $counted = $this->locked($clientId, function () use ($stateKey, $now): int {
      $windowData = $this->counter($stateKey, ['count' => 0, 'window_start' => $now]);
      if (!is_array($windowData) || $now - (int) ($windowData['window_start'] ?? 0) >= 60) {
        $windowData = ['count' => 0, 'window_start' => $now];
      }
      $windowData['count']++;
      $this->state->set($stateKey, $windowData);
      return (int) $windowData['count'];
    });
    // The lock was not free: the line is written.
    return $counted ?? 1;
  }

  /**
   * Check if a write operation is allowed.
   *
   * @param string $operationType
   *   The type of operation: 'write', 'delete', 'structure', 'admin'.
   * @param int $items
   *   How many items the call writes: each one counts.
   *
   * @return array
   *   ['allowed' => bool, 'error' => string|null, 'retry_after' => int|null]
   */
  public function checkLimit(string $operationType = 'write', int $items = 1): array {
    // A call of many items counts each one: a batch of 50 was one write.
    $items = max(1, $items);
    $config = $this->configFactory->get('mcp_tools.settings');

    // Check if rate limiting is enabled.
    if (!$config->get('rate_limiting.enabled')) {
      return ['allowed' => TRUE, 'error' => NULL, 'retry_after' => NULL];
    }

    $operationType = strtolower(trim($operationType));
    // Treat "admin" operations as "structure" changes
    // (most restrictive bucket).
    if ($operationType === 'admin') {
      $operationType = 'structure';
    }

    $clientId = $this->getClientIdentifier();
    $now = time();

    // One check and count at a time per client: the counters are read and
    // written in two steps, and two calls at once both got under the limit.
    return $this->locked($clientId, fn(): array => $this->checkAndRecord($clientId, $operationType, $now, $items)) ?? self::BUSY;
  }

  /**
   * {@inheritdoc}
   */
  public function allowance(string $operationType = 'write'): int {
    $config = $this->configFactory->get('mcp_tools.settings');
    if (!$config->get('rate_limiting.enabled')) {
      return PHP_INT_MAX;
    }
    $operationType = strtolower(trim($operationType));
    if ($operationType === 'admin') {
      $operationType = 'structure';
    }
    // The windows checkAndRecord() checks for this type.
    $windows = [['write', 'minute', 60], ['write', 'hour', 3600]];
    if (in_array($operationType, ['delete', 'structure'], TRUE)) {
      $windows[] = [$operationType, 'hour', 3600];
    }
    $clientId = $this->getClientIdentifier();
    $now = time();
    $left = PHP_INT_MAX;
    foreach ($windows as [$type, $window, $seconds]) {
      $limitKey = $this->getLimitKey($type, $window);
      $limit = (int) ($config->get("rate_limiting.$limitKey") ?? self::DEFAULT_LIMITS[$limitKey] ?? PHP_INT_MAX);
      $data = $this->counter(self::STATE_PREFIX . "$clientId.$type.$window", ['count' => 0, 'window_start' => $now]);
      $used = $now - (int) $data['window_start'] >= $seconds ? 0 : (int) $data['count'];
      $left = min($left, max(0, $limit - $used));
    }
    return $left;
  }

  /**
   * Runs a check or a count under the client's lock.
   *
   * @return mixed
   *   What it gave back, or NULL when the lock was not free.
   */
  protected function locked(string $clientId, callable $count): mixed {
    $lockName = 'mcp_tools_rate_limit:' . $clientId;
    if ($this->lock !== NULL && !$this->lock->acquire($lockName, 5)) {
      $this->lock->wait($lockName, 1);
      if (!$this->lock->acquire($lockName, 5)) {
        return NULL;
      }
    }
    try {
      return $count();
    }
    finally {
      $this->lock?->release($lockName);
    }
  }

  /**
   * A counter as it is stored now.
   *
   * State keeps a copy per request. Read through it, the counter was the one
   * from before the call that held the lock.
   */
  protected function counter(string $stateKey, mixed $default = NULL): mixed {
    return $this->keyValue !== NULL
      ? $this->keyValue->get('state')->get($stateKey, $default)
      : $this->state->get($stateKey, $default);
  }

  /**
   * The check and the count of checkLimit(), under its lock.
   */
  protected function checkAndRecord(string $clientId, string $operationType, int $now, int $items): array {
    // Always enforce the global write limits for *all* operation types.
    $minuteCheck = $this->checkWindow($clientId, 'minute', 60, 'write', $now, $items);
    if (!$minuteCheck['allowed']) {
      return $minuteCheck;
    }

    $hourCheck = $this->checkWindow($clientId, 'hour', 3600, 'write', $now, $items);
    if (!$hourCheck['allowed']) {
      return $hourCheck;
    }

    // Apply per-operation type limits (in addition to global write limits).
    if ($operationType === 'delete') {
      $deleteCheck = $this->checkWindow($clientId, 'hour', 3600, 'delete', $now, $items);
      if (!$deleteCheck['allowed']) {
        return $deleteCheck;
      }
    }

    if ($operationType === 'structure') {
      $structureCheck = $this->checkWindow($clientId, 'hour', 3600, 'structure', $now, $items);
      if (!$structureCheck['allowed']) {
        return $structureCheck;
      }
    }

    // Record this operation.
    $this->recordOperation($clientId, $operationType, $now, $items);

    return ['allowed' => TRUE, 'error' => NULL, 'retry_after' => NULL];
  }

  /**
   * Check if an expensive read operation is allowed.
   *
   * These limits are separate from write operation rate limiting and are meant
   * to protect site performance from expensive read scans.
   *
   * @param string $operation
   *   Read operation key (e.g., 'broken_link_scan', 'content_search').
   *
   * @return array
   *   Array with keys: allowed (bool), error (string|null),
   *   retry_after (int|null), code (string|null).
   */
  public function checkReadLimit(string $operation): array {
    $operation = strtolower(trim($operation));
    $config = $this->configFactory->get('mcp_tools.settings');

    // Resolve per-operation window and limit.
    $window = NULL;
    $windowSeconds = NULL;
    $limit = NULL;

    if ($operation === 'broken_link_scan') {
      $window = 'hour';
      $windowSeconds = 3600;
      $limit = (int) ($config->get('rate_limits.broken_link_scan.max_per_hour') ?? 10);
    }
    elseif ($operation === 'where_used') {
      // The search a question before a delete makes (WhereUsed). It runs
      // before the delete is counted, and a question that is declined
      // counts for nothing.
      $window = 'minute';
      $windowSeconds = 60;
      $limit = (int) ($config->get('rate_limits.where_used.max_per_minute') ?? 30);
    }
    elseif ($operation === 'content_search') {
      $window = 'minute';
      $windowSeconds = 60;
      $limit = (int) ($config->get('rate_limits.content_search.max_per_minute') ?? 30);
    }
    else {
      // Unknown operation: do not rate limit by default.
      return ['allowed' => TRUE, 'error' => NULL, 'retry_after' => NULL, 'code' => NULL];
    }

    // Treat non-positive limits as unlimited.
    if ($limit <= 0) {
      return ['allowed' => TRUE, 'error' => NULL, 'retry_after' => NULL, 'code' => NULL];
    }

    $clientId = $this->getClientIdentifier();
    $now = time();

    return $this->locked($clientId, function () use ($clientId, $operation, $window, $windowSeconds, $limit, $now): array {
      $stateKey = self::READ_STATE_PREFIX . "$clientId.$operation.$window";
      $windowData = $this->counter($stateKey, ['count' => 0, 'window_start' => $now]);

      if ($now - $windowData['window_start'] >= $windowSeconds) {
        $windowData = ['count' => 0, 'window_start' => $now];
      }

      if ($windowData['count'] >= $limit) {
        $retryAfter = $windowData['window_start'] + $windowSeconds - $now;
        return [
          'allowed' => FALSE,
          'error' => "Rate limit exceeded: Maximum $limit $operation operations per $window. Try again in $retryAfter seconds.",
          'retry_after' => $retryAfter,
          'code' => ErrorCode::RATE_LIMIT_EXCEEDED,
        ];
      }

      $windowData['count']++;
      $this->state->set($stateKey, $windowData);

      return ['allowed' => TRUE, 'error' => NULL, 'retry_after' => NULL, 'code' => NULL];
    }) ?? self::BUSY;
  }

  /**
   * Check rate limit for a specific time window.
   *
   * @param string $clientId
   *   Client identifier.
   * @param string $window
   *   Window name ('minute' or 'hour').
   * @param int $windowSeconds
   *   Window duration in seconds.
   * @param string $operationType
   *   Operation type.
   * @param int $now
   *   Current timestamp.
   * @param int $items
   *   How many items the call writes: each one counts.
   *
   * @return array
   *   Check result.
   */
  protected function checkWindow(string $clientId, string $window, int $windowSeconds, string $operationType, int $now, int $items = 1): array {
    $config = $this->configFactory->get('mcp_tools.settings');

    // Get the appropriate limit.
    $limitKey = $this->getLimitKey($operationType, $window);
    $limit = $config->get("rate_limiting.$limitKey") ?? self::DEFAULT_LIMITS[$limitKey] ?? PHP_INT_MAX;

    // Get current count for this window.
    $stateKey = self::STATE_PREFIX . "$clientId.$operationType.$window";
    $windowData = $this->counter($stateKey, ['count' => 0, 'window_start' => $now]);

    // Check if we're in a new window.
    if ($now - $windowData['window_start'] >= $windowSeconds) {
      // Reset the window.
      $windowData = ['count' => 0, 'window_start' => $now];
      $this->state->set($stateKey, $windowData);
    }

    // Check if limit exceeded.
    if ($windowData['count'] + $items > $limit) {
      $retryAfter = $windowData['window_start'] + $windowSeconds - $now;
      $left = max(0, $limit - $windowData['count']);
      if ($items > $limit) {
        $error = "Rate limit: this call has $items items, and at most $limit $operationType operations per $window are allowed. Split it into calls of at most $limit items.";
      }
      elseif ($items > 1 && $left > 0) {
        $error = "Rate limit: this call has $items items, and $left of $limit $operationType operations per $window are left. Send at most $left items now, or wait $retryAfter seconds.";
      }
      else {
        $error = "Rate limit exceeded: Maximum $limit $operationType operations per $window. Try again in $retryAfter seconds.";
      }
      return [
        'allowed' => FALSE,
        'error' => $error,
        'retry_after' => $retryAfter,
        'code' => ErrorCode::RATE_LIMIT_EXCEEDED,
      ];
    }

    return ['allowed' => TRUE, 'error' => NULL, 'retry_after' => NULL];
  }

  /**
   * Record an operation for rate limiting.
   *
   * @param string $clientId
   *   Client identifier.
   * @param string $operationType
   *   Operation type.
   * @param int $now
   *   Current timestamp.
   * @param int $items
   *   How many items the call writes: each one counts.
   */
  protected function recordOperation(string $clientId, string $operationType, int $now, int $items = 1): void {
    // Update minute window.
    $this->incrementWindow($clientId, $operationType, 'minute', 60, $now, $items);

    // Update hour window.
    $this->incrementWindow($clientId, $operationType, 'hour', 3600, $now, $items);

    // Also track general 'write' for specific types.
    if ($operationType !== 'write') {
      $this->incrementWindow($clientId, 'write', 'minute', 60, $now, $items);
      $this->incrementWindow($clientId, 'write', 'hour', 3600, $now, $items);
    }
  }

  /**
   * Increment counter for a rate limit window.
   *
   * @param string $clientId
   *   Client identifier.
   * @param string $operationType
   *   Operation type.
   * @param string $window
   *   Window name.
   * @param int $windowSeconds
   *   Window duration.
   * @param int $now
   *   Current timestamp.
   * @param int $items
   *   How many items the call writes: each one counts.
   */
  protected function incrementWindow(string $clientId, string $operationType, string $window, int $windowSeconds, int $now, int $items = 1): void {
    $stateKey = self::STATE_PREFIX . "$clientId.$operationType.$window";
    $windowData = $this->counter($stateKey, ['count' => 0, 'window_start' => $now]);

    // Check if we're in a new window.
    if ($now - $windowData['window_start'] >= $windowSeconds) {
      $windowData = ['count' => 0, 'window_start' => $now];
    }

    $windowData['count'] += $items;
    $this->state->set($stateKey, $windowData);
    $before = $this->counted[$stateKey] ?? NULL;
    $this->counted[$stateKey] = [
      'window' => $windowData['window_start'],
      'count' => ($before !== NULL && $before['window'] === $windowData['window_start'] ? $before['count'] : 0) + $items,
    ];
  }

  /**
   * Gives back one count that checkLimit() recorded.
   *
   * For a call that was counted and then did not run. It undoes exactly what
   * recordOperation() did for the type, and never takes a count below zero.
   *
   * @param string $operationType
   *   The type that was passed to checkLimit().
   */
  public function refund(string $operationType = 'write'): void {
    if (!$this->configFactory->get('mcp_tools.settings')->get('rate_limiting.enabled')) {
      return;
    }
    $operationType = strtolower(trim($operationType));
    if ($operationType === 'admin') {
      $operationType = 'structure';
    }
    $clientId = $this->getClientIdentifier();
    $types = $operationType === 'write' ? ['write'] : [$operationType, 'write'];
    // Without the lock the count stays: too many, never too few.
    $this->locked($clientId, function () use ($clientId, $types): void {
      foreach ($types as $type) {
        foreach (['minute', 'hour'] as $window) {
          $stateKey = self::STATE_PREFIX . "$clientId.$type.$window";
          $windowData = $this->counter($stateKey);
          // Only to the window this process counted the call in: another
          // call may have opened the next one since.
          $counted = $this->counted[$stateKey] ?? NULL;
          if ($counted === NULL || $counted['count'] < 1 || !is_array($windowData) || ($windowData['window_start'] ?? NULL) !== $counted['window']) {
            continue;
          }
          $this->counted[$stateKey]['count']--;
          if (($windowData['count'] ?? 0) > 0) {
            $windowData['count']--;
            $this->state->set($stateKey, $windowData);
          }
        }
      }
    });
  }

  /**
   * Get the limit configuration key for an operation type and window.
   *
   * @param string $operationType
   *   Operation type.
   * @param string $window
   *   Window name.
   *
   * @return string
   *   Configuration key.
   */
  protected function getLimitKey(string $operationType, string $window): string {
    return match ($operationType) {
      'delete' => 'max_deletes_per_hour',
      'structure' => 'max_structure_changes_per_hour',
      default => $window === 'minute' ? 'max_writes_per_minute' : 'max_writes_per_hour',
    };
  }

  /**
   * Get a unique identifier for the current client/connection.
   *
   * SECURITY: This identifier is used for rate limiting. We use multiple
   * factors to make spoofing more difficult:
   * - HTTP: the server-provided client ID attribute alone, from any
   *   address; else the IP address and the client ID header when it is
   *   trusted; else the signed-in user, from any address; else the IP
   * - Drush (STDIO), which has a request of its own: that request's address,
   *   one for every command, so that a reset reaches the server
   * - CLI without a request: Process ID + parent PID + user ID (harder to
   *   spoof than env vars)
   *
   * @return string
   *   Client identifier (SHA-256 hash).
   */
  protected function getClientIdentifier(): string {
    $request = $this->requestStack->getCurrentRequest();

    if ($request) {
      // The IP and, when there is one, the client id the server set (the
      // API key of the HTTP transport). Not the User-Agent or the
      // Accept-Language: the client chooses those, and a new one on each
      // call was a new bucket.
      $ip = $request->getClientIp() ?? 'unknown';

      $trustedClientId = '';
      $attributes = $request->attributes ?? NULL;
      if ($attributes && method_exists($attributes, 'get')) {
        $trustedClientId = (string) $attributes->get('mcp_tools.client_id', '');
      }

      $trustHeader = (bool) $this->configFactory->get('mcp_tools.settings')->get('rate_limiting.trust_client_id_header');
      $headerClientId = $trustHeader ? (string) $request->headers->get('X-MCP-Client-Id', '') : '';

      $clientId = $trustedClientId !== '' ? $trustedClientId : $headerClientId;

      // The server's own client id is the client, from any address: with
      // the address in the bucket, a key that called from another one had
      // its limits afresh.
      if ($trustedClientId !== '') {
        return hash('sha256', 'client:' . $trustedClientId);
      }
      if ($clientId) {
        return hash('sha256', $ip . ':' . $clientId);
      }

      // Through MCP Server or the AI bridge there is no client id: by
      // address alone, a new one was a fresh limit, and two people behind
      // one shared a limit. Not on the command line: Drush runs "mcp:reset-
      // limits" and "mcp:status" as nobody, and they are for the STDIO
      // server of any user.
      if (!$this->onCommandLine() && $this->currentUser?->isAuthenticated()) {
        return hash('sha256', 'user:' . $this->currentUser->id());
      }

      return hash('sha256', $ip);
    }

    // SECURITY: For CLI/STDIO transport, use system-level identifiers
    // that are harder to spoof than environment variables.
    // Combine: process ID, parent process ID, and effective user ID.
    $processId = getmypid();
    $parentPid = function_exists('posix_getppid') ? posix_getppid() : 0;
    $userId = function_exists('posix_geteuid') ? posix_geteuid() : 0;

    // Include a machine-specific secret if available
    // (from Drupal's private key).
    $privateKeyValue = '';
    if ($this->privateKey !== NULL) {
      try {
        $privateKeyValue = $this->privateKey->get() ?? '';
      }
      catch (\Exception $e) {
        // Ignore if service unavailable.
      }
    }

    $cliIdentifier = sprintf(
      'cli:%d:%d:%d:%s',
      $processId,
      $parentPid,
      $userId,
      substr(hash('sha256', $privateKeyValue), 0, 16)
    );

    return hash('sha256', $cliIdentifier);
  }

  /**
   * Get current rate limit status for a client.
   *
   * @return array
   *   Current usage statistics.
   */
  public function getStatus(): array {
    $config = $this->configFactory->get('mcp_tools.settings');
    $clientId = $this->getClientIdentifier();
    $now = time();

    $status = [
      'enabled' => (bool) $config->get('rate_limiting.enabled'),
      'client_id' => substr($clientId, 0, 12) . '...',
      'limits' => [
        'writes_per_minute' => $config->get('rate_limiting.max_writes_per_minute') ?? self::DEFAULT_LIMITS['max_writes_per_minute'],
        'writes_per_hour' => $config->get('rate_limiting.max_writes_per_hour') ?? self::DEFAULT_LIMITS['max_writes_per_hour'],
        'deletes_per_hour' => $config->get('rate_limiting.max_deletes_per_hour') ?? self::DEFAULT_LIMITS['max_deletes_per_hour'],
        'structure_changes_per_hour' => $config->get('rate_limiting.max_structure_changes_per_hour') ?? self::DEFAULT_LIMITS['max_structure_changes_per_hour'],
      ],
      'current_usage' => [],
    ];

    if ($status['enabled']) {
      // Get current counts.
      foreach (['write', 'delete', 'structure'] as $opType) {
        $minuteKey = self::STATE_PREFIX . "$clientId.$opType.minute";
        $hourKey = self::STATE_PREFIX . "$clientId.$opType.hour";

        $minuteData = $this->state->get($minuteKey, ['count' => 0, 'window_start' => $now]);
        $hourData = $this->state->get($hourKey, ['count' => 0, 'window_start' => $now]);

        // Reset if window expired.
        if ($now - $minuteData['window_start'] >= 60) {
          $minuteData = ['count' => 0, 'window_start' => $now];
        }
        if ($now - $hourData['window_start'] >= 3600) {
          $hourData = ['count' => 0, 'window_start' => $now];
        }

        $status['current_usage'][$opType] = [
          'minute' => $minuteData['count'],
          'hour' => $hourData['count'],
        ];
      }
    }

    return $status;
  }

  /**
   * Whether this runs on the command line, and not behind a web server.
   */
  protected function onCommandLine(): bool {
    return PHP_SAPI === 'cli';
  }

  /**
   * Reset rate limits for a client (admin function).
   *
   * @param string|null $clientId
   *   Client ID to reset, or NULL for current client.
   */
  public function resetLimits(?string $clientId = NULL): void {
    $clientId = $clientId ?? $this->getClientIdentifier();

    foreach (['write', 'delete', 'structure'] as $opType) {
      foreach (['minute', 'hour'] as $window) {
        $stateKey = self::STATE_PREFIX . "$clientId.$opType.$window";
        $this->state->delete($stateKey);
      }
    }
  }

}
