<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Unit\Storage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\State\StateInterface;
use Drupal\mcp_tools_remote\Storage\DrupalStateStorage;
use Drupal\Tests\mcp_tools\Traits\StubUnlessExpectedTrait;
use PHPUnit\Framework\TestCase;

/**
 * Tests for DrupalStateStorage.
 */
#[CoversClass(DrupalStateStorage::class)]
#[Group('mcp_tools_remote')]
final class DrupalStateStorageTest extends TestCase {

  use StubUnlessExpectedTrait;

  /**
   * The tests that set expectations on each shared double.
   *
   * @see self::doubleFor()
   */
  private const TESTS_WITH_EXPECTATIONS = [
    'state' => [
      'testGetAllReturnsEmptyArrayWhenNoData',
      'testGetAllReturnsStoredKeys',
      'testGetAllHandlesInvalidData',
      'testSetAllStoresKeys',
      'testGetReturnsKeyData',
      'testGetReturnsNullForMissingKey',
      'testGetReturnsNullForInvalidRecord',
      'testSetAddsNewKey',
      'testSetUpdatesExistingKey',
      'testDeleteRemovesExistingKey',
      'testDeleteReturnsFalseForMissingKey',
    ],
  ];

  private StateInterface $state;
  private DrupalStateStorage $storage;

  protected function setUp(): void {
    parent::setUp();
    $this->state = $this->doubleFor('state', StateInterface::class);
    $this->storage = new DrupalStateStorage($this->state);
  }

  public function testGetAllReturnsEmptyArrayWhenNoData(): void {
    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn([]);

    $result = $this->storage->getAll();

    $this->assertSame([], $result);
  }

  public function testGetAllReturnsStoredKeys(): void {
    $keys = [
      'key1' => ['name' => 'Test Key 1', 'hash' => 'abc123'],
      'key2' => ['name' => 'Test Key 2', 'hash' => 'def456'],
    ];

    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn($keys);

    $result = $this->storage->getAll();

    $this->assertSame($keys, $result);
  }

  public function testGetAllHandlesInvalidData(): void {
    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn('invalid');

    $result = $this->storage->getAll();

    $this->assertSame([], $result);
  }

  public function testSetAllStoresKeys(): void {
    $keys = [
      'key1' => ['name' => 'Test Key', 'hash' => 'abc123'],
    ];

    $this->state->expects($this->once())
      ->method('set')
      ->with('mcp_tools_remote.api_keys', $keys);

    $this->storage->setAll($keys);
  }

  public function testGetReturnsKeyData(): void {
    $keys = [
      'key1' => ['name' => 'Test Key', 'hash' => 'abc123'],
    ];

    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn($keys);

    $result = $this->storage->get('key1');

    $this->assertSame(['name' => 'Test Key', 'hash' => 'abc123'], $result);
  }

  public function testGetReturnsNullForMissingKey(): void {
    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn([]);

    $result = $this->storage->get('nonexistent');

    $this->assertNull($result);
  }

  public function testGetReturnsNullForInvalidRecord(): void {
    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn(['key1' => 'invalid_string']);

    $result = $this->storage->get('key1');

    $this->assertNull($result);
  }

  public function testSetAddsNewKey(): void {
    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn([]);

    $this->state->expects($this->once())
      ->method('set')
      ->with('mcp_tools_remote.api_keys', [
        'key1' => ['name' => 'New Key', 'hash' => 'abc123'],
      ]);

    $this->storage->set('key1', ['name' => 'New Key', 'hash' => 'abc123']);
  }

  public function testSetUpdatesExistingKey(): void {
    $existingKeys = [
      'key1' => ['name' => 'Old Name', 'hash' => 'old123'],
    ];

    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn($existingKeys);

    $this->state->expects($this->once())
      ->method('set')
      ->with('mcp_tools_remote.api_keys', [
        'key1' => ['name' => 'New Name', 'hash' => 'new456'],
      ]);

    $this->storage->set('key1', ['name' => 'New Name', 'hash' => 'new456']);
  }

  public function testDeleteRemovesExistingKey(): void {
    $existingKeys = [
      'key1' => ['name' => 'Test Key', 'hash' => 'abc123'],
      'key2' => ['name' => 'Keep Key', 'hash' => 'def456'],
    ];

    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn($existingKeys);

    $this->state->expects($this->once())
      ->method('set')
      ->with('mcp_tools_remote.api_keys', [
        'key2' => ['name' => 'Keep Key', 'hash' => 'def456'],
      ]);

    $result = $this->storage->delete('key1');

    $this->assertTrue($result);
  }

  public function testDeleteReturnsFalseForMissingKey(): void {
    $this->state->method('get')
      ->with('mcp_tools_remote.api_keys', [])
      ->willReturn([]);

    $this->state->expects($this->never())->method('set');

    $result = $this->storage->delete('nonexistent');

    $this->assertFalse($result);
  }

  /**
   * A key's use, noted after the key was revoked, does not bring it back.
   *
   * Each request notes when its key was last used, and wrote all keys back
   * as it had read them: a key revoked in between was there again.
   */
  public function testUseOfAKeyDoesNotBringBackARevokedOne(): void {
    // What is stored, and this request's older copy of it.
    $stored = ['a' => ['hash' => 'x'], 'b' => ['hash' => 'y']];
    $copy = $stored;
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnCallback(function () use (&$copy) {
      return $copy;
    });
    $state->method('resetCache')->willReturnCallback(function () use (&$copy, &$stored): void {
      $copy = $stored;
    });
    $state->method('set')->willReturnCallback(function (string $key, array $value) use (&$copy, &$stored): void {
      $copy = $stored = $value;
    });
    $storage = new DrupalStateStorage($state);

    // Another process revokes b. Then this one notes that a was used.
    unset($stored['b']);
    $storage->set('a', ['hash' => 'x', 'last_used' => 5]);
    $this->assertSame(['a'], array_keys($stored), 'A revoked key came back.');

    // And a request of b itself, let in before, ends after the revocation.
    $storage->set('b', ['hash' => 'y', 'last_used' => 6]);
    $this->assertSame(['a'], array_keys($stored), 'A revoked key came back by its own use.');

    // A key made elsewhere stays, and a new one is stored.
    $stored['c'] = ['hash' => 'z'];
    $storage->set('d', ['hash' => 'w', 'last_used' => NULL]);
    $this->assertSame(['a', 'c', 'd'], array_keys($stored));
    $stored['e'] = ['hash' => 'v'];
    $this->assertTrue($storage->delete('a'));
    $this->assertSame(['c', 'd', 'e'], array_keys($stored));
  }

  /**
   * A use is noted at most once a minute.
   *
   * Every request took the lock and wrote all keys back to note the time,
   * and a burst of requests waited on one another for it (audit of
   * 1.0.0-beta43).
   */
  public function testAUseIsNotedAtMostOnceAMinute(): void {
    $record = ['label' => 'Agent', 'scopes' => ['read'], 'created' => 1000, 'last_used' => 5000];
    $kept = ['k1' => $record];
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturnCallback(static function () use (&$kept): array {
      return $kept;
    });
    $writes = 0;
    $state->method('set')->willReturnCallback(static function (string $name, array $value) use (&$kept, &$writes): void {
      $kept = $value;
      $writes++;
    });
    $storage = new DrupalStateStorage($state);

    $storage->set('k1', ['last_used' => 5030] + $record);
    $this->assertSame(0, $writes, 'A use 30 seconds after the last one was written.');
    $storage->set('k1', ['last_used' => 5061] + $record);
    $this->assertSame(1, $writes);
    $this->assertSame(5061, $kept['k1']['last_used']);
    // Anything else is written at once.
    $storage->set('k1', ['scopes' => ['read', 'write'], 'last_used' => 5062] + $record);
    $this->assertSame(2, $writes);
  }

}
