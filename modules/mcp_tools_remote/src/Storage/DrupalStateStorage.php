<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Storage;

use CodeWheel\McpSecurity\ApiKey\Storage\StorageInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\State\StateInterface;

/**
 * Drupal State API storage adapter for MCP HTTP Security.
 *
 * Bridges Drupal's State API to the framework-agnostic StorageInterface.
 */
final class DrupalStateStorage implements StorageInterface {

  private const STATE_KEY = 'mcp_tools_remote.api_keys';

  public function __construct(
    private readonly StateInterface $state,
    private readonly ?LockBackendInterface $lock = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getAll(): array {
    $data = $this->state->get(self::STATE_KEY, []);
    return is_array($data) ? $data : [];
  }

  /**
   * {@inheritdoc}
   */
  public function setAll(array $keys): void {
    $this->state->set(self::STATE_KEY, $keys);
  }

  /**
   * {@inheritdoc}
   */
  public function get(string $keyId): ?array {
    $all = $this->getAll();
    $record = $all[$keyId] ?? NULL;
    return is_array($record) ? $record : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function set(string $keyId, array $data): void {
    // A use is noted at most once a minute: every request took the lock
    // and wrote all keys back to note the time, and a burst of requests
    // waited on one another for it (audit of 1.0.0-beta43).
    if ($this->onlyRecentUse($this->get($keyId), $data)) {
      return;
    }
    $this->locked(function () use ($keyId, $data): void {
      $all = $this->getAll();
      // Noting the use of a key that is gone would bring it back.
      if (!isset($all[$keyId]) && !empty($data['last_used'])) {
        return;
      }
      $all[$keyId] = $data;
      $this->setAll($all);
    });
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $keyId): bool {
    return $this->locked(function () use ($keyId): bool {
      $all = $this->getAll();
      if (!isset($all[$keyId])) {
        return FALSE;
      }
      unset($all[$keyId]);
      $this->setAll($all);
      return TRUE;
    });
  }

  /**
   * Whether a write would only move the time of use by under a minute.
   *
   * @param array<string, mixed>|null $stored
   *   The record as it is.
   * @param array<string, mixed> $data
   *   The record as it would be.
   */
  private function onlyRecentUse(?array $stored, array $data): bool {
    if ($stored === NULL || !isset($data['last_used'], $stored['last_used'])) {
      return FALSE;
    }
    $rest = static fn(array $record): array => array_diff_key($record, ['last_used' => TRUE]);
    $moved = (int) $data['last_used'] - (int) $stored['last_used'];
    return $rest($data) == $rest($stored) && $moved >= 0 && $moved < 60;
  }

  /**
   * Reads the keys as they are now and changes them, one process at a time.
   *
   * All keys are one value. A request that wrote back the copy it had read
   * earlier undid a revocation made in between.
   */
  private function locked(callable $change): mixed {
    $name = 'mcp_tools_remote.api_keys';
    for ($tries = 0; $this->lock !== NULL && !$this->lock->acquire($name, 5); $tries++) {
      if ($tries === 5) {
        throw new \RuntimeException('The API keys are being changed by another process. Try again.');
      }
      $this->lock->wait($name, 1);
    }
    try {
      $this->state->resetCache();
      return $change();
    }
    finally {
      $this->lock?->release($name);
    }
  }

}
