<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_batch\Unit\Service;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools_batch\Service\BatchService;
use Drupal\Tests\UnitTestCase;

#[\PHPUnit\Framework\Attributes\CoversClass(\Drupal\mcp_tools_batch\Service\BatchService::class)]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools_batch')]
#[\PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations]
final class BatchServiceTest extends UnitTestCase {

  private function mockTime(): TimeInterface {
    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(time());
    return $time;
  }

  private function createService(): BatchService {
    return new class(
      $this->createStub(EntityTypeManagerInterface::class),
      $this->createStub(EntityFieldManagerInterface::class),
      $this->createStub(AccountProxyInterface::class),
      $this->createStub(AccessManager::class),
      $this->createStub(AuditLogger::class),
      $this->createStub(TimeInterface::class),
    ) extends BatchService {

      public function normalizeField(string $fieldName, mixed $value, array $definitions): mixed {
        return $this->normalizeFieldValue($fieldName, $value, $definitions);
      }

    };
  }

  private function createBatchService(array $overrides = []): BatchService {
    return new BatchService(
      $overrides['entity_type_manager'] ?? $this->createStub(EntityTypeManagerInterface::class),
      $overrides['entity_field_manager'] ?? $this->createStub(EntityFieldManagerInterface::class),
      $overrides['current_user'] ?? $this->createStub(AccountProxyInterface::class),
      $overrides['access_manager'] ?? $this->createStub(AccessManager::class),
      $overrides['audit_logger'] ?? $this->createStub(AuditLogger::class),
      $overrides['time'] ?? $this->mockTime(),
    );
  }

  public function testNormalizeFieldValueMapsKnownTypes(): void {
    $service = $this->createService();

    $text = $this->createStub(FieldDefinitionInterface::class);
    $text->method('getType')->willReturn('text_with_summary');

    $entityRef = $this->createStub(FieldDefinitionInterface::class);
    $entityRef->method('getType')->willReturn('entity_reference');

    $link = $this->createStub(FieldDefinitionInterface::class);
    $link->method('getType')->willReturn('link');

    $datetime = $this->createStub(FieldDefinitionInterface::class);
    $datetime->method('getType')->willReturn('datetime');

    $definitions = [
      'body' => $text,
      'field_tags' => $entityRef,
      'field_link' => $link,
      'field_date' => $datetime,
    ];

    $this->assertSame(
      ['value' => 'Hello', 'format' => 'basic_html'],
      $service->normalizeField('body', 'Hello', $definitions),
    );

    $this->assertSame(
      ['target_id' => 123],
      $service->normalizeField('field_tags', 123, $definitions),
    );

    $this->assertSame(
      ['uri' => 'https://example.com'],
      $service->normalizeField('field_link', 'https://example.com', $definitions),
    );

    $this->assertSame(
      ['value' => '2026-01-01T00:00:00'],
      $service->normalizeField('field_date', '2026-01-01T00:00:00', $definitions),
    );

    // If definitions are missing, return the original value.
    $this->assertSame('x', $service->normalizeField('field_missing', 'x', $definitions));
  }

  public function testCreateMultipleContentCreatesItemsViaStorage(): void {
    $accessManager = $this->createStub(AccessManager::class);
    $accessManager->method('canWrite')->willReturn(TRUE);

    $currentUser = $this->createStub(AccountProxyInterface::class);
    $currentUser->method('id')->willReturn(99);

    $nodeTypeStorage = $this->createMock(EntityStorageInterface::class);
    $nodeTypeStorage->method('load')->with('article')->willReturn(new \stdClass());

    $node = new class() {
      public function save(): void {}
      public function id(): int { return 123; }
      public function uuid(): string { return 'uuid-123'; }
      public function setCreatedTime(int $timestamp): void {}
      public function setChangedTime(int $timestamp): void {}
      public function toUrl(): object {
        return new class() { public function toString(): string { return '/node/123'; } };
      }
    };

    $nodeStorage = $this->createMock(EntityStorageInterface::class);
    $nodeStorage->expects($this->once())
      ->method('create')
      ->with($this->callback(static function (array $values): bool {
        return $values['type'] === 'article'
          && $values['title'] === 'Hello'
          && $values['uid'] === 99
          && $values['body'] === ['value' => 'Body', 'format' => 'basic_html']
          && $values['field_tags'] === ['target_id' => 123]
          && $values['field_link'] === ['uri' => 'https://example.com'];
      }))
      ->willReturn($node);

    $entityTypeManager = $this->createStub(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['node_type', $nodeTypeStorage],
      ['node', $nodeStorage],
    ]);

    $text = $this->createStub(FieldDefinitionInterface::class);
    $text->method('getType')->willReturn('text_with_summary');
    $entityRef = $this->createStub(FieldDefinitionInterface::class);
    $entityRef->method('getType')->willReturn('entity_reference');
    $link = $this->createStub(FieldDefinitionInterface::class);
    $link->method('getType')->willReturn('link');

    $entityFieldManager = $this->createMock(EntityFieldManagerInterface::class);
    $entityFieldManager->method('getFieldDefinitions')->with('node', 'article')->willReturn([
      'body' => $text,
      'field_tags' => $entityRef,
      'field_link' => $link,
    ]);

    $auditLogger = $this->createMock(AuditLogger::class);
    $auditLogger->expects($this->once())->method('logSuccess');

    $service = $this->createBatchService([
      'entity_type_manager' => $entityTypeManager,
      'entity_field_manager' => $entityFieldManager,
      'current_user' => $currentUser,
      'access_manager' => $accessManager,
      'audit_logger' => $auditLogger,
    ]);

    $result = $service->createMultipleContent('article', [
      [
        'title' => 'Hello',
        'fields' => [
          'body' => 'Body',
          'tags' => 123,
          'link' => 'https://example.com',
        ],
      ],
    ]);

    $this->assertTrue($result['success']);
    $this->assertSame(1, $result['data']['created_count']);
    $this->assertSame('/node/123', $result['data']['created'][0]['url']);
  }

  // The redirect import's tests: RedirectDestinationKernelTest in
  // mcp_tools_redirect (the copy here had no tool, removed in beta25).

}
