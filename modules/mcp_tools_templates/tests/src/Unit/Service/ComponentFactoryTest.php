<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_templates\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\MediaSourceInterface;
use Drupal\media\Entity\MediaType;
use Drupal\views\Entity\View;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\mcp_tools_templates\Service\ComponentFactory;
use Drupal\taxonomy\VocabularyInterface;
use Drupal\Tests\mcp_tools\Traits\StubUnlessExpectedTrait;
use Drupal\Tests\UnitTestCase;
use Drupal\user\RoleInterface;
use Psr\Log\LoggerInterface;

/**
 * Tests for ComponentFactory.
 */
#[CoversClass(ComponentFactory::class)]
#[Group('mcp_tools_templates')]
final class ComponentFactoryTest extends UnitTestCase {

  use StubUnlessExpectedTrait;

  /**
   * The tests that set expectations on each shared double.
   *
   * @see self::doubleFor()
   */
  private const TESTS_WITH_EXPECTATIONS = [
    'entityTypeManager' => [
      'testCreateVocabulariesEmpty',
      'testCreateVocabulariesCreatesNew',
      'testCreateVocabulariesSkipsExisting',
      'testCreateVocabulariesHandlesException',
      'testCreateRolesCreatesNew',
      'testCreateRolesSkipsExisting',
      'testCreateContentTypesSkipsExisting',
      'testCreateMediaTypesModuleNotInstalled',
      'testCreateMediaTypesCreatesNew',
      'testCreateWebformsModuleNotInstalled',
      'testCreateViewsCreatesNew',
      'testCreateViewsWithPageDisplay',
      'testCreateViewsWithBlockDisplay',
      'testATemplateViewHasAccessAndAStatusFilter',
      'testCreateViewsSkipsExisting',
      'testConfigureFieldDisplayLogsWarningOnException',
    ],
    'logger' => [
      'testConfigureFieldDisplayLogsWarningOnException',
    ],
  ];

  private EntityTypeManagerInterface $entityTypeManager;
  private LoggerInterface $logger;
  private ComponentFactory $factory;

  protected function setUp(): void {
    parent::setUp();
    $this->entityTypeManager = $this->doubleFor('entityTypeManager', EntityTypeManagerInterface::class);
    $this->logger = $this->doubleFor('logger', LoggerInterface::class);

    $this->factory = new ComponentFactory(
      $this->entityTypeManager,
      $this->logger,
    );
  }

  public function testCreateVocabulariesEmpty(): void {
    $storage = $this->createStub(EntityStorageInterface::class);
    $this->entityTypeManager->method('getStorage')
      ->with('taxonomy_vocabulary')
      ->willReturn($storage);

    $result = $this->factory->createVocabularies([], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertEmpty($result['skipped']);
    $this->assertEmpty($result['errors']);
  }

  public function testCreateVocabulariesCreatesNew(): void {
    $vocabulary = $this->createStub(VocabularyInterface::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturn($vocabulary);

    $this->entityTypeManager->method('getStorage')
      ->with('taxonomy_vocabulary')
      ->willReturn($storage);

    $result = $this->factory->createVocabularies([
      'tags' => ['label' => 'Tags', 'description' => 'Free tagging'],
    ], TRUE);

    $this->assertCount(1, $result['created']);
    $this->assertSame('vocabulary', $result['created'][0]['type']);
    $this->assertSame('tags', $result['created'][0]['id']);
  }

  public function testCreateVocabulariesSkipsExisting(): void {
    $existing = $this->createStub(VocabularyInterface::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn($existing);

    $this->entityTypeManager->method('getStorage')
      ->with('taxonomy_vocabulary')
      ->willReturn($storage);

    $result = $this->factory->createVocabularies([
      'tags' => ['label' => 'Tags'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['skipped']);
    $this->assertSame('tags', $result['skipped'][0]['id']);
  }

  public function testCreateVocabulariesHandlesException(): void {
    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willThrowException(new \Exception('Database error'));

    $this->entityTypeManager->method('getStorage')
      ->with('taxonomy_vocabulary')
      ->willReturn($storage);

    $result = $this->factory->createVocabularies([
      'tags' => ['label' => 'Tags'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['errors']);
    $this->assertStringContainsString('Database error', $result['errors'][0]['error']);
  }

  public function testCreateRolesCreatesNew(): void {
    $role = $this->createStub(RoleInterface::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturn($role);

    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($storage);

    $result = $this->factory->createRoles([
      'editor' => [
        'label' => 'Editor',
        'permissions' => ['access content', 'create article content'],
      ],
    ], TRUE);

    $this->assertCount(1, $result['created']);
    $this->assertSame('role', $result['created'][0]['type']);
    $this->assertSame('editor', $result['created'][0]['id']);
  }

  public function testCreateRolesSkipsExisting(): void {
    $existing = $this->createStub(RoleInterface::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn($existing);

    $this->entityTypeManager->method('getStorage')
      ->with('user_role')
      ->willReturn($storage);

    $result = $this->factory->createRoles([
      'editor' => ['label' => 'Editor'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['skipped']);
  }

  public function testCreateContentTypesCreatesNew(): void {
    // Use EntityInterface instead of NodeType to avoid constant dependency.
    $nodeType = $this->createStub(EntityInterface::class);

    $nodeTypeStorage = $this->createStub(EntityStorageInterface::class);
    $nodeTypeStorage->method('load')->willReturn(NULL);
    $nodeTypeStorage->method('create')->willReturn($nodeType);

    $this->entityTypeManager->method('getStorage')
      ->willReturnCallback(function ($type) use ($nodeTypeStorage) {
        if ($type === 'node_type') {
          return $nodeTypeStorage;
        }
        return $this->createStub(EntityStorageInterface::class);
      });

    $result = $this->factory->createContentTypes([
      'blog' => ['label' => 'Blog Post', 'description' => 'Blog content'],
    ], TRUE);

    $this->assertCount(1, $result['created']);
    $this->assertSame('content_type', $result['created'][0]['type']);
    $this->assertSame('blog', $result['created'][0]['id']);
  }

  public function testCreateContentTypesSkipsExisting(): void {
    // Use EntityInterface instead of NodeType to avoid constant dependency.
    $existing = $this->createStub(EntityInterface::class);

    $nodeTypeStorage = $this->createStub(EntityStorageInterface::class);
    $nodeTypeStorage->method('load')->willReturn($existing);

    $this->entityTypeManager->method('getStorage')
      ->with('node_type')
      ->willReturn($nodeTypeStorage);

    $result = $this->factory->createContentTypes([
      'blog' => ['label' => 'Blog Post'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['skipped']);
  }

  public function testCreateMediaTypesModuleNotInstalled(): void {
    $this->entityTypeManager->method('getStorage')
      ->with('media_type')
      ->willThrowException(new \Exception('Module not installed'));

    $result = $this->factory->createMediaTypes([
      'document' => ['label' => 'Document'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['errors']);
    $this->assertStringContainsString('Media module not installed', $result['errors'][0]['error']);
  }

  public function testCreateMediaTypesCreatesNew(): void {
    // A media type as Drupal's is: its source makes the source field.
    $fieldStorage = $this->createStub(FieldStorageDefinitionInterface::class);
    $field = $this->createStub(FieldConfig::class);
    $field->method('getName')->willReturn('field_media_document');
    $field->method('getFieldStorageDefinition')->willReturn($this->createStub(FieldStorageConfig::class));
    $source = $this->createStub(MediaSourceInterface::class);
    $source->method('createSourceField')->willReturn($field);
    $mediaType = $this->createStub(MediaType::class);
    $mediaType->method('getSource')->willReturn($source);
    $set = [];
    $mediaType->method('set')->willReturnCallback(function ($key, $value) use (&$set, $mediaType) {
      $set[$key] = $value;
      return $mediaType;
    });

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturn($mediaType);

    $this->entityTypeManager->method('getStorage')
      ->with('media_type')
      ->willReturn($storage);

    $result = $this->factory->createMediaTypes([
      'document' => ['label' => 'Document', 'source' => 'file'],
    ], TRUE);

    $this->assertCount(1, $result['created'], json_encode($result['errors']));
    $this->assertSame('media_type', $result['created'][0]['type']);
    // The type alone could take no media: it has its source field now.
    $this->assertSame(['source_field' => 'field_media_document'], $set['source_configuration'] ?? NULL);
  }

  public function testCreateWebformsModuleNotInstalled(): void {
    $this->entityTypeManager->method('getStorage')
      ->with('webform')
      ->willThrowException(new \Exception('Module not installed'));

    $result = $this->factory->createWebforms([
      'contact' => ['label' => 'Contact Form'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['errors']);
    $this->assertStringContainsString('Webform module not installed', $result['errors'][0]['error']);
  }

  public function testCreateViewsCreatesNew(): void {
    $view = $this->createStub(View::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturn($view);

    $this->entityTypeManager->method('getStorage')
      ->with('view')
      ->willReturn($storage);

    $result = $this->factory->createViews([
      'content_list' => [
        'label' => 'Content List',
        'description' => 'Lists content',
        'pager' => 25,
        'style' => 'table',
      ],
    ], TRUE);

    $this->assertCount(1, $result['created']);
    $this->assertSame('view', $result['created'][0]['type']);
    $this->assertSame('content_list', $result['created'][0]['id']);
  }

  public function testCreateViewsWithPageDisplay(): void {
    $view = $this->createStub(View::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturn($view);

    $this->entityTypeManager->method('getStorage')
      ->with('view')
      ->willReturn($storage);

    $result = $this->factory->createViews([
      'content_list' => [
        'label' => 'Content List',
        'display' => ['page' => '/content-list'],
      ],
    ], TRUE);

    $this->assertCount(1, $result['created']);
  }

  public function testCreateViewsWithBlockDisplay(): void {
    $view = $this->createStub(View::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturn($view);

    $this->entityTypeManager->method('getStorage')
      ->with('view')
      ->willReturn($storage);

    $result = $this->factory->createViews([
      'content_list' => [
        'label' => 'Content List',
        'display' => ['block' => TRUE],
      ],
    ], TRUE);

    $this->assertCount(1, $result['created']);
  }

  /**
   * A template's view is not open to everyone, and lists only published.
   */
  public function testATemplateViewHasAccessAndAStatusFilter(): void {
    $view = $this->createStub(View::class);
    $given = NULL;
    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn(NULL);
    $storage->method('create')->willReturnCallback(function (array $values) use (&$given, $view) {
      $given = $values;
      return $view;
    });
    $this->entityTypeManager->method('getStorage')->with('view')->willReturn($storage);

    $this->factory->createViews(['recent' => ['label' => 'Recent', 'display' => ['page' => '/articles']]], TRUE);
    $options = $given['display']['default']['display_options'] ?? [];
    $this->assertSame(['type' => 'perm', 'options' => ['perm' => 'access content']], $options['access'] ?? NULL, 'A template view at /articles had no access rule.');
    $this->assertSame('1', $options['filters']['status']['value'] ?? NULL, 'A template view listed unpublished content.');
  }

  public function testCreateViewsSkipsExisting(): void {
    $existing = $this->createStub(View::class);

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturn($existing);

    $this->entityTypeManager->method('getStorage')
      ->with('view')
      ->willReturn($storage);

    $result = $this->factory->createViews([
      'content_list' => ['label' => 'Content List'],
    ], TRUE);

    $this->assertEmpty($result['created']);
    $this->assertCount(1, $result['skipped']);
  }

  public function testConfigureFieldDisplayLogsWarningOnException(): void {
    $formDisplayStorage = $this->createStub(EntityStorageInterface::class);
    $formDisplayStorage->method('load')->willReturn(NULL);
    $formDisplayStorage->method('create')
      ->willThrowException(new \Exception('Display configuration error'));

    $this->entityTypeManager->method('getStorage')
      ->with('entity_form_display')
      ->willReturn($formDisplayStorage);

    $this->logger->expects($this->once())
      ->method('warning')
      ->with(
        'Failed to configure display for field @field: @error',
        $this->anything()
      );

    $this->factory->configureFieldDisplay('node', 'article', 'field_test', [
      'type' => 'string',
      'label' => 'Test Field',
    ]);
  }

}
