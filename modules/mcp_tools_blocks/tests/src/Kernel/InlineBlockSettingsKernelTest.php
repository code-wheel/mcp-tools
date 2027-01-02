<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_blocks\Kernel;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Layout Builder's inline block is not placed in a region.
 *
 * Its setting block_serialized is PHP's serialized form of a block, which
 * Drupal unserializes with any class when the block is shown. Drupal's own
 * block pages never offer the plugin; the tools took it with the setting.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_blocks')]
final class InlineBlockSettingsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'block', 'block_content', 'layout_discovery', 'layout_builder',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_blocks',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'block_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'filter', 'node', 'block_content', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content', 'administer blocks', 'mcp_tools use blocks']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Placing one, and giving one that is there the setting.
   */
  public function testNoSerializedBlockIsTaken(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $woken = serialize(new WokenMarker());
    WokenMarker::$times = 0;
    $placed = $service->placeBlock('inline_block:basic', 'content', ['id' => 'hidden', 'settings' => ['block_serialized' => $woken]]);
    $block = Block::load('hidden');
    try {
      $block?->access('view', new AnonymousUserSession());
    }
    catch (\Throwable) {
      // The marker is not a block: what came before that is what counts.
    }
    $this->assertSame(0, WokenMarker::$times, 'A class named in a block setting was made when a visitor saw the page: ' . json_encode($placed));
    $this->assertFalse($placed['success'], json_encode($placed));
    $this->assertNull($block);

    // One that is there already, made by other means.
    Block::create(['id' => 'there', 'plugin' => 'inline_block:basic', 'theme' => 'stark', 'region' => 'content', 'settings' => []])->save();
    $changed = $service->configureBlock('there', ['settings' => ['block_serialized' => $woken]]);
    $this->assertFalse($changed['success'], json_encode($changed));
    $this->assertEmpty(Block::load('there')->get('settings')['block_serialized'] ?? NULL);
  }

  /**
   * Blocks Drupal's own block page never offers are not listed or placed.
   */
  public function testBlocksTheBlockPageHidesAreNotOffered(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $listed = array_column($service->listAvailableBlocks()['data']['blocks'], 'plugin_id');
    $this->assertContains('system_branding_block', $listed);
    // Hidden by a filter hook of Layout Builder, and by its definition.
    foreach (['inline_block:basic', 'node_syndicate_block'] as $hidden) {
      $this->assertNotContains($hidden, $listed);
      $placed = $service->placeBlock($hidden, 'content', ['id' => 'nope']);
      $this->assertFalse($placed['success'], json_encode($placed));
      $this->assertStringContainsString('mcp_list_available_blocks', $placed['error']);
      $this->assertSame(str_starts_with($hidden, 'inline_block:'), str_contains($placed['error'], 'Layout Builder'), $placed['error']);
      $this->assertNull(Block::load('nope'));
    }
  }

  /**
   * The serialized block is no setting of any block, at any depth.
   */
  public function testNoSerializedBlockInAnySetting(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $this->assertTrue($service->placeBlock('system_branding_block', 'content', ['id' => 'brand'])['success']);
    $before = Block::load('brand')->get('settings');
    foreach ([['block_serialized' => 'x'], ['label' => ['a' => ['block_serialized' => 'x']]]] as $settings) {
      $placed = $service->placeBlock('system_branding_block', 'content', ['id' => 'nope', 'settings' => $settings]);
      $this->assertFalse($placed['success'], json_encode($placed));
      $this->assertStringContainsString('block_serialized', $placed['error']);
      $this->assertNull(Block::load('nope'));
      $changed = $service->configureBlock('brand', ['settings' => $settings]);
      $this->assertFalse($changed['success'], json_encode($changed));
      $this->assertSame($before, Block::load('brand')->get('settings'));
    }
  }

}

/**
 * Counts how often PHP made one from its serialized form.
 */
final class WokenMarker {

  /**
   * How often.
   */
  public static int $times = 0;

  /**
   * Counts.
   */
  public function __wakeup(): void {
    self::$times++;
  }

}
