<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_jsonapi\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools_jsonapi\Service\JsonApiService;
use Drupal\Tests\mcp_tools\Traits\StubUnlessExpectedTrait;
use Drupal\Tests\UnitTestCase;

#[CoversClass(JsonApiService::class)]
#[Group('mcp_tools_jsonapi')]
final class JsonApiServiceTest extends UnitTestCase {

  use StubUnlessExpectedTrait;

  /**
   * The tests that set expectations on each shared double.
   *
   * @see self::doubleFor()
   */
  private const TESTS_WITH_EXPECTATIONS = [
    'entityRepository' => [
      'testGetEntityReturnsErrorWhenNotFound',
    ],
  ];

  private EntityTypeManagerInterface $entityTypeManager;
  private ResourceTypeRepositoryInterface $resourceTypeRepository;
  private EntityRepositoryInterface $entityRepository;
  private ConfigFactoryInterface $configFactory;
  private AccessManager $accessManager;
  private AuditLogger $auditLogger;
  private AccountProxyInterface $currentUser;
  private JsonApiService $service;

  protected function setUp(): void {
    parent::setUp();

    $this->entityTypeManager = $this->createStub(EntityTypeManagerInterface::class);
    $this->resourceTypeRepository = $this->createStub(ResourceTypeRepositoryInterface::class);
    $this->entityRepository = $this->doubleFor('entityRepository', EntityRepositoryInterface::class);
    $this->configFactory = $this->createMock(ConfigFactoryInterface::class);
    $this->accessManager = $this->createStub(AccessManager::class);
    $this->auditLogger = $this->createStub(AuditLogger::class);
    $this->currentUser = $this->createStub(AccountProxyInterface::class);

    // Default config mock.
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(function ($key) {
      return match ($key) {
        'allowed_entity_types' => [],
        'blocked_entity_types' => ['user', 'shortcut'],
        'allow_write_operations' => TRUE,
        'max_items_per_page' => 50,
        'include_relationships' => FALSE,
        default => NULL,
      };
    });
    $this->configFactory->method('get')->with('mcp_tools_jsonapi.settings')->willReturn($config);

    $this->service = new JsonApiService(
      $this->entityTypeManager,
      $this->resourceTypeRepository,
      $this->entityRepository,
      $this->configFactory,
      $this->accessManager,
      $this->auditLogger,
      $this->currentUser,
    );
  }

  public function testGetEntityReturnsErrorForBlockedType(): void {
    $result = $this->service->getEntity('user', 'some-uuid');

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('not accessible', $result['error']);
  }

  public function testGetEntityReturnsErrorForHardcodedBlockedType(): void {
    // 'shortcut' is in ALWAYS_BLOCKED constant.
    $result = $this->service->getEntity('shortcut', 'some-uuid');

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('not accessible', $result['error']);
  }

  public function testGetEntityReturnsErrorWhenNotFound(): void {
    $this->entityRepository->method('loadEntityByUuid')
      ->with('node', 'missing-uuid')
      ->willReturn(NULL);

    $result = $this->service->getEntity('node', 'missing-uuid');

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('not found', $result['error']);
  }

  public function testListEntitiesReturnsErrorForBlockedType(): void {
    $result = $this->service->listEntities('user');

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('not accessible', $result['error']);
  }

  public function testCreateEntityReturnsErrorWhenWriteDisabled(): void {
    $this->accessManager->method('canWrite')->willReturn(FALSE);
    $this->accessManager->method('getWriteAccessDenied')->willReturn([
      'success' => FALSE,
      'error' => 'Write access denied',
    ]);

    $result = $this->service->createEntity('node', 'article', ['title' => 'Test']);

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('denied', $result['error']);
  }

  public function testCreateEntityReturnsErrorForBlockedType(): void {
    $this->accessManager->method('canWrite')->willReturn(TRUE);

    $result = $this->service->createEntity('user', 'user', ['name' => 'test']);

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('not accessible', $result['error']);
  }

  public function testUpdateEntityReturnsErrorWhenWriteDisabled(): void {
    $this->accessManager->method('canWrite')->willReturn(FALSE);
    $this->accessManager->method('getWriteAccessDenied')->willReturn([
      'success' => FALSE,
      'error' => 'Write access denied',
    ]);

    $result = $this->service->updateEntity('node', 'some-uuid', ['title' => 'New Title']);

    $this->assertFalse($result['success']);
  }

  public function testDeleteEntityReturnsErrorWhenWriteDisabled(): void {
    $this->accessManager->method('canWrite')->willReturn(FALSE);
    $this->accessManager->method('getWriteAccessDenied')->willReturn([
      'success' => FALSE,
      'error' => 'Write access denied',
    ]);

    $result = $this->service->deleteEntity('node', 'some-uuid');

    $this->assertFalse($result['success']);
  }

  public function testDeleteEntityReturnsErrorForBlockedType(): void {
    $this->accessManager->method('canWrite')->willReturn(TRUE);

    $result = $this->service->deleteEntity('user', 'some-uuid');

    $this->assertFalse($result['success']);
    $this->assertStringContainsString('not accessible', $result['error']);
  }

  public function testDiscoverTypesReturnsArray(): void {
    $this->resourceTypeRepository->method('all')->willReturn([]);

    $result = $this->service->discoverTypes();

    $this->assertTrue($result['success']);
    $this->assertArrayHasKey('data', $result);
    $this->assertArrayHasKey('types', $result['data']);
    $this->assertIsArray($result['data']['types']);
  }

  /**
   * A type gives a bundle label and the supports flags only when it has them.
   *
   * Most types have no bundle of their own and support neither revisions
   * nor translations: on the full site those were a good part of 8,598
   * characters, saying null and false. A configuration type is not one of
   * them: these tools are for content (audit before 1.0.0).
   */
  public function testDiscoverTypesGivesOnlyWhatATypeHas(): void {
    $action = $this->createStub(ResourceType::class);
    $action->method('getEntityTypeId')->willReturn('action');
    $action->method('getBundle')->willReturn('action');
    $action->method('getTypeName')->willReturn('action--action');
    $action->method('isInternal')->willReturn(FALSE);
    $file = $this->createStub(ResourceType::class);
    $file->method('getEntityTypeId')->willReturn('file');
    $file->method('getBundle')->willReturn('file');
    $file->method('getTypeName')->willReturn('file--file');
    $file->method('isInternal')->willReturn(FALSE);
    $node = $this->createStub(ResourceType::class);
    $node->method('getEntityTypeId')->willReturn('node');
    $node->method('getBundle')->willReturn('node');
    $node->method('getTypeName')->willReturn('node--node');
    $node->method('isInternal')->willReturn(FALSE);
    $this->resourceTypeRepository->method('all')->willReturn([$action, $file, $node]);

    $definitions = [
      'action' => $this->entityType('Action', FALSE, FALSE, FALSE),
      'file' => $this->entityType('File', FALSE, FALSE),
      'node' => $this->entityType('Content', TRUE, FALSE),
    ];
    $this->entityTypeManager->method('getDefinition')->willReturnCallback(fn(string $id) => $definitions[$id]);

    $types = $this->service->discoverTypes()['data']['types'];

    $this->assertCount(2, $types);
    $this->assertSame(['entity_type' => 'file', 'bundle' => 'file', 'resource_type' => 'file--file', 'label' => 'File'], $types[0]);
    $this->assertSame(['entity_type' => 'node', 'bundle' => 'node', 'resource_type' => 'node--node', 'label' => 'Content', 'supports_revisions' => TRUE], $types[1]);
  }

  /**
   * An entity type with a label and what it supports.
   */
  private function entityType(string $label, bool $revisions, bool $translations, bool $content = TRUE): EntityTypeInterface {
    $type = $this->createStub(EntityTypeInterface::class);
    $type->method('getLabel')->willReturn($label);
    $type->method('isRevisionable')->willReturn($revisions);
    $type->method('isTranslatable')->willReturn($translations);
    $type->method('entityClassImplements')->willReturn($content);
    return $type;
  }

}
