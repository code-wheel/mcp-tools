<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheCollector;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\mcp_tools\Approval\ApprovalGate;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tracks whether an MCP tool call is currently executing.
 *
 * This is used to scope side effects (like config-change tracking) to MCP
 * invocations only, without affecting normal Drupal admin actions.
 *
 * It also drops what this process remembers at the start of each tool call.
 * The STDIO server is one PHP process for a whole client session, and
 * Drupal keeps State, config, loaded entities, field lists, permissions and
 * cache tag counts in memory for the life of a process. Without the reset
 * in enter(), a call would answer from whatever the process read first,
 * however long ago.
 *
 * It is not a new request: Drupal remembers more than this resets. What
 * bundles exist and which workflow covers them, the languages and anything
 * a newly installed module adds stay as first read, until the server is
 * started again.
 */
class McpToolCallContext {

  /**
   * The state of the call that is running, for the whole PHP process.
   *
   * A call outlives this service: a tool that enables a module or clears
   * all caches rebuilds the container inside the call, and the new
   * container makes a new instance. The STDIO server's handler kept the old
   * one, so a yes or an approval it noted there was missing from the new
   * one the tool asked (the approval queue opened a second request for a
   * call a person had approved, 1.0.0-beta49's sweep), and the audit lines
   * after the rebuild had no call ID. Every instance reads and writes this
   * one state, as AccessManager keeps the STDIO session's scopes.
   *
   * - depth: how deep the calls are nested;
   * - correlationId: the ID of the outermost call;
   * - confirmed: the yeses of the client's user, by fiber, then by plugin
   *   ID. One flag for the process was a yes for every call in it: a call
   *   that the STDIO server ran in another fiber while the asked one
   *   waited, and a tool that a confirmed tool called (audit of
   *   1.0.0-beta43). "*" is a yes for any tool of that fiber's call;
   * - admitted: calls a person approved in Drupal, let in at the door and
   *   not yet run, each for one tool and its arguments
   *   (ApprovalGate::key()) with the approval request it took, taken once
   *   by the tool's own check. Not per fiber: MCP Server's door checks a
   *   call outside the fiber the MCP SDK then runs the tool in. Cleared
   *   with the outermost call, as a yes is;
   * - doors: open doors. MCP Server's door holds what it let in until its
   *   POST ends. Not a call (no correlation ID, no caches reset): the tools
   *   the POST runs are each a call of their own, as without the door;
   * - approved: the approval request a call runs on, per fiber, for the
   *   audit line.
   *
   * @var array{depth: int, correlationId: ?string, confirmed: array<int, array<string, true>>, admitted: array<int, array{0: string, 1: int}>, doors: int, approved: array<int, int>}
   */
  private static array $call = self::IDLE;

  /**
   * The state with no call running.
   */
  /**
   * The call this instance last emptied its container's copies for.
   */
  private ?string $freshFor = NULL;

  private const IDLE = [
    'depth' => 0,
    'correlationId' => NULL,
    'confirmed' => [],
    'admitted' => [],
    'doors' => 0,
    'approved' => [],
  ];

  /**
   * Constructs the context.
   *
   * @param \Drupal\Core\State\StateInterface|null $state
   *   The state service, flushed and reset at the start of each tool call.
   * @param \Drupal\Core\Config\ConfigFactoryInterface|null $configFactory
   *   The config factory, whose in-memory config objects are dropped.
   * @param \Drupal\Core\Cache\MemoryCache\MemoryCacheInterface|null $entityMemoryCache
   *   The in-memory entity cache, emptied.
   * @param \Drupal\Core\Cache\CacheTagsChecksumInterface|null $cacheTagsChecksum
   *   The cache tag checksum service, whose remembered counts are dropped.
   * @param \Drupal\Core\Cache\CacheBackendInterface|null $accessPolicyMemoryCache
   *   Core's per-process cache of the permissions worked out for accounts.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface|null $entityFieldManager
   *   The field manager, whose in-memory field lists are dropped.
   * @param \Symfony\Component\HttpFoundation\RequestStack|null $requestStack
   *   The request stack, whose request time is moved on to now.
   */
  public function __construct(
    private readonly ?StateInterface $state = NULL,
    private readonly ?ConfigFactoryInterface $configFactory = NULL,
    private readonly ?MemoryCacheInterface $entityMemoryCache = NULL,
    private readonly ?CacheTagsChecksumInterface $cacheTagsChecksum = NULL,
    private readonly ?CacheBackendInterface $accessPolicyMemoryCache = NULL,
    private readonly ?EntityFieldManagerInterface $entityFieldManager = NULL,
    private readonly ?RequestStack $requestStack = NULL,
  ) {
    // Made while a call runs (a container rebuilt inside it): that call
    // goes on. Otherwise nothing of an earlier one is kept.
    if (self::$call['depth'] === 0 && self::$call['doors'] === 0) {
      self::$call = self::IDLE;
    }
  }

  /**
   * Mark the beginning of a tool call.
   */
  public function enter(): void {
    if (self::$call['depth'] === 0) {
      self::$call['correlationId'] = $this->generateCorrelationId();
      self::$call['confirmed'] = [];
      self::$call['approved'] = [];
    }
    // Each instance empties its own container's copies once per call: one
    // made by a container rebuilt inside the call holds services of its own,
    // which the outermost enter() did not reach.
    if ($this->freshFor !== self::$call['correlationId']) {
      $this->freshFor = self::$call['correlationId'];
      // State loads its values once per object. In the long-running stdio
      // server that would serve every call the values of the first read, so
      // each call starts like a new request: destruct() writes what the
      // last call left pending, as the end of a request does, and reset()
      // forgets this process's copy (Drupal 10's destruct() does not).
      // resetCache() would also delete the cache entry all requests share.
      if ($this->state instanceof CacheCollector) {
        $this->state->destruct();
        $this->state->reset();
      }
      else {
        $this->state?->resetCache();
      }
      // Config objects and loaded entities are kept per process, and cache
      // items are trusted against tag counts remembered per process. Other
      // processes change all three behind this one's back. The caches all
      // requests share stay as they are; only this process's own copies go.
      $this->configFactory?->reset();
      $this->entityMemoryCache?->deleteAll();
      $this->cacheTagsChecksum?->reset();
      // Core also keeps the permissions it worked out for each account in a
      // memory cache of its own. Without this a permission removed from a
      // role by another process stayed in force for the life of the server.
      $this->accessPolicyMemoryCache?->deleteAll();
      // The field lists per bundle are kept per process as well. A field
      // another process added was unknown here, and its value was dropped
      // when content was saved. Switching the caches off empties the lists
      // in memory and leaves the cache all requests share alone.
      $this->entityFieldManager?->useCaches(FALSE);
      $this->entityFieldManager?->useCaches(TRUE);
      // The request time too. Drupal dates what is made and changed, and
      // tells what has expired, by the time of the request, and the
      // long-running stdio server kept the one it started with: an hour
      // in, a new account was an hour old and an update was dated before
      // the content it changed. Eight services were given the clock one by
      // one; every other save, and everything else that asks the request
      // time, still had the old one. Over HTTP a call starts with its
      // request, so this changes nothing there.
      $now = time();
      foreach (array_filter([$this->requestStack?->getCurrentRequest(), $this->requestStack?->getMainRequest()]) as $request) {
        if ((int) $request->server->get('REQUEST_TIME') < $now) {
          $request->server->set('REQUEST_TIME', $now);
          $request->server->set('REQUEST_TIME_FLOAT', microtime(TRUE));
        }
      }
      if ((int) ($_SERVER['REQUEST_TIME'] ?? $now) < $now) {
        $_SERVER['REQUEST_TIME'] = $now;
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(TRUE);
      }
    }
    self::$call['depth']++;
  }

  /**
   * Mark the end of a tool call.
   */
  public function leave(): void {
    if (self::$call['depth'] > 0) {
      self::$call['depth']--;
    }
    if (self::$call['depth'] === 0) {
      self::$call['correlationId'] = NULL;
      self::$call['confirmed'] = [];
      self::$call['approved'] = [];
      if (self::$call['doors'] === 0) {
        self::$call['admitted'] = [];
      }
    }
  }

  /**
   * MCP Server's door opens for a POST: what it lets in waits for the tools.
   */
  public function openDoor(): void {
    self::$call['doors']++;
  }

  /**
   * The POST is done: what the door let in and no tool took goes.
   */
  public function closeDoor(): void {
    if (self::$call['doors'] > 0) {
      self::$call['doors']--;
    }
    if (self::$call['doors'] === 0 && self::$call['depth'] === 0) {
      self::$call['admitted'] = [];
    }
  }

  /**
   * A person approved this call in Drupal: it is confirmed, and says so.
   *
   * @param string $pluginId
   *   The tool.
   * @param int $requestId
   *   The approval request it runs on.
   */
  public function markApproved(string $pluginId, int $requestId): void {
    $this->markConfirmedByUser($pluginId);
    $this->noteApproval($requestId);
  }

  /**
   * The running call took this approval: for its audit line, no yes more.
   *
   * @param int $requestId
   *   The approval request.
   */
  public function noteApproval(int $requestId): void {
    self::$call['approved'][self::fiber()] = $requestId;
  }

  /**
   * The approval request the running call was approved by, or NULL.
   */
  public function approvalRequest(): ?int {
    return self::$call['approved'][self::fiber()] ?? NULL;
  }

  /**
   * A call let in at the door with a person's approval in Drupal.
   *
   * @param string $pluginId
   *   The tool.
   * @param array $arguments
   *   The arguments the caller sent.
   * @param int $requestId
   *   The approval request it took.
   */
  public function admitApproved(string $pluginId, array $arguments, int $requestId): void {
    try {
      self::$call['admitted'][] = [ApprovalGate::key($pluginId, $arguments), $requestId];
    }
    catch (\InvalidArgumentException) {
      // Arguments that cannot be compared: no call can take it.
    }
  }

  /**
   * Takes the approval a call was let in with: once.
   *
   * The tool's own check takes it when the call runs; the door takes it
   * back for a call that did not run, to give the approval back.
   *
   * @param string $pluginId
   *   The tool.
   * @param array $arguments
   *   The arguments, as sent (NULL for one not sent is the same).
   *
   * @return int|null
   *   The approval request, or NULL when this call was not let in so.
   */
  public function takeAdmitted(string $pluginId, array $arguments): ?int {
    try {
      $key = ApprovalGate::key($pluginId, $arguments);
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
    foreach (self::$call['admitted'] as $at => [$admitted, $requestId]) {
      if ($admitted === $key) {
        unset(self::$call['admitted'][$at]);
        return $requestId;
      }
    }
    return NULL;
  }

  /**
   * Notes that the client's user was asked about this call and said yes.
   *
   * The audit lines of the call say so. It holds until the call ends, for
   * the call of this fiber only.
   *
   * @param string|null $pluginId
   *   The tool the yes was for, or NULL for any tool of this call.
   */
  public function markConfirmedByUser(?string $pluginId = NULL): void {
    self::$call['confirmed'][self::fiber()][$pluginId ?? '*'] = TRUE;
  }

  /**
   * Whether the client's user said yes to the call that is running.
   *
   * @param string|null $pluginId
   *   The tool that asks, or NULL for a yes to anything in this call.
   */
  public function wasConfirmedByUser(?string $pluginId = NULL): bool {
    $mine = self::$call['confirmed'][self::fiber()] ?? [];
    return $pluginId === NULL ? $mine !== [] : isset($mine['*']) || isset($mine[$pluginId]);
  }

  /**
   * The fiber the code runs in: each MCP call has its own.
   */
  private static function fiber(): int {
    $fiber = \Fiber::getCurrent();
    return $fiber === NULL ? 0 : spl_object_id($fiber);
  }

  /**
   * Returns whether a tool call is currently executing.
   */
  public function isActive(): bool {
    return self::isRunning();
  }

  /**
   * Whether a call runs in this PHP process, asked without this service.
   *
   * For hooks that run on every save of the site, where nearly none is a
   * tool's: they build no service to learn that.
   */
  public static function isRunning(): bool {
    return self::$call['depth'] > 0;
  }

  /**
   * Returns a correlation ID for the current tool call (if active).
   */
  public function getCorrelationId(): ?string {
    return self::$call['correlationId'];
  }

  /**
   * Generate a correlation ID for log grouping.
   */
  private function generateCorrelationId(): string {
    try {
      return bin2hex(random_bytes(8));
    }
    catch (\Throwable) {
      return substr(hash('sha256', uniqid('', TRUE)), 0, 16);
    }
  }

}
