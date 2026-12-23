<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_image_styles\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Config\ConfigManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\image\ImageEffectInterface;
use Drupal\image\ImageEffectPluginCollection;
use Drupal\image\ImageEffectManager;
use Drupal\image\ImageStyleInterface;
use Drupal\mcp_tools_image_styles\Service\ImageStyleService;
use Drupal\Tests\UnitTestCase;

#[CoversClass(ImageStyleService::class)]
#[Group('mcp_tools_image_styles')]
final class ImageStyleServiceTest extends UnitTestCase {

  public function testCreateImageStyleValidatesNameAndExisting(): void {
    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('load')->willReturnMap([
      ['exists', (object) ['id' => 'exists']],
      ['bad-name', NULL],
    ]);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('image_style')->willReturn($storage);

    $service = new ImageStyleService($entityTypeManager, $this->createStub(ImageEffectManager::class));

    $exists = $service->createImageStyle('exists', 'Exists');
    $this->assertFalse($exists['success']);
    $this->assertSame('ALREADY_EXISTS', $exists['code']);

    $invalid = $service->createImageStyle('bad-name', 'Bad');
    $this->assertFalse($invalid['success']);
    $this->assertSame('VALIDATION_ERROR', $invalid['code']);
  }

  public function testDeleteImageStyleReturnsUsageWhenNotForced(): void {
    $style = $this->createMock(ImageStyleInterface::class);
    $style->method('label')->willReturn('Test Style');

    $styleStorage = $this->createMock(EntityStorageInterface::class);
    $styleStorage->method('load')->with('test')->willReturn($style);

    // What depends on the style is asked of Drupal's config manager, as
    // Drupal's own delete form asks, as a dry run: a display that shows the style is
    // changed to go on without it.
    $style->method('getConfigDependencyName')->willReturn('image.style.test');
    $display = $this->createStub(ConfigEntityInterface::class);
    $display->method('getConfigDependencyName')->willReturn('core.entity_view_display.node.article.default');
    $display->method('label')->willReturn('Article, default');
    $configManager = $this->createMock(ConfigManagerInterface::class);
    $configManager->method('getConfigEntitiesToChangeOnDependencyRemoval')
      ->with('config', ['image.style.test'], TRUE)
      ->willReturn(['update' => [$display], 'delete' => [], 'unchanged' => []]);

    $entityTypeManager = $this->createStub(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->willReturnMap([
      ['image_style', $styleStorage],
    ]);

    $service = new ImageStyleService($entityTypeManager, $this->createStub(ImageEffectManager::class), $configManager);

    $result = $service->deleteImageStyle('test', FALSE);
    $this->assertFalse($result['success']);
    $this->assertSame('ENTITY_IN_USE', $result['code']);
    $this->assertSame(['core.entity_view_display.node.article.default'], $result['usage']);

    $style->expects($this->once())->method('delete');
    $forced = $service->deleteImageStyle('test', TRUE);
    $this->assertTrue($forced['success']);
  }

  public function testAddRemoveAndListEffects(): void {
    $style = $this->createMock(ImageStyleInterface::class);
    $style->method('addImageEffect')->willReturn('uuid-1');
    $style->expects($this->exactly(2))->method('save');
    // A style always has an effect collection; this one has no effects yet.
    $collection = $this->createStub(ImageEffectPluginCollection::class);
    $collection->method('getIterator')->willReturn(new \ArrayIterator([]));
    $style->method('getEffects')->willReturn($collection);

    $effect = $this->createStub(ImageEffectInterface::class);
    $effect->method('label')->willReturn('Scale');

    $style->method('getEffect')->willReturn($effect);
    $style->expects($this->once())->method('deleteImageEffect')->with($effect);

    $styleStorage = $this->createMock(EntityStorageInterface::class);
    $styleStorage->method('load')->with('test')->willReturn($style);

    $effects = $this->createMock(ImageEffectManager::class);
    $effects->method('getDefinitions')->willReturn([
      'image_scale' => ['label' => 'Scale', 'description' => 'Scale'],
    ]);
    // The settings a scale effect has, as Drupal's own declares them.
    $effect->method('defaultConfiguration')->willReturn(['width' => NULL, 'height' => NULL, 'upscale' => FALSE]);
    $effects->method('createInstance')->with('image_scale')->willReturn($effect);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('image_style')->willReturn($styleStorage);

    $service = new ImageStyleService($entityTypeManager, $effects);

    $unknown = $service->addImageEffect('test', 'missing', []);
    $this->assertFalse($unknown['success']);
    $this->assertSame('VALIDATION_ERROR', $unknown['code']);

    $added = $service->addImageEffect('test', 'image_scale', ['width' => 100]);
    $this->assertTrue($added['success']);
    $this->assertSame('uuid-1', $added['effect_uuid']);

    $removed = $service->removeImageEffect('test', 'uuid-1');
    $this->assertTrue($removed['success']);

    $list = $service->listImageEffects();
    $this->assertSame(1, $list['total']);
    $this->assertSame('image_scale', $list['effects'][0]['id']);
  }

}
