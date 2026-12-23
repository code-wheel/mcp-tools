<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_layout_builder\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A field block knows which entity it shows, and a section where it went.
 *
 * Only the block id was saved, so a field block had no context mapping
 * and a page of the bundle could not render it. A section past the end
 * was appended, and the answer gave the position asked.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_layout_builder')]
final class FieldBlockKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'layout_discovery', 'layout_builder', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_layout_builder'];

  /**
   * The block is mapped, the page renders, the section says where it is.
   */
  public function testAFieldBlockRendersOnItsPage(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_layout_builder.layout_builder');
    $this->assertTrue($service->enableLayoutBuilder('node', 'page')['success']);

    $section = $service->addSection('node', 'page', 'layout_onecol', 99);
    $this->assertTrue($section['success'], (string) ($section['error'] ?? ''));
    $this->assertSame($section['data']['section_count'] - 1, $section['data']['delta'], 'The answer gave a position the section is not at.');

    $block = $service->addBlock('node', 'page', $section['data']['delta'], 'content', 'field_block:node:page:title');
    $this->assertTrue($block['success'], (string) ($block['error'] ?? ''));
    $display = $this->container->get('entity_type.manager')->getStorage('entity_view_display')->load('node.page.default');
    $component = $display->getSection($section['data']['delta'])->getComponent($block['data']['component_uuid']);
    $this->assertSame('layout_builder.entity', $component->get('configuration')['context_mapping']['entity'] ?? NULL, 'The field block was saved without the entity it shows.');

    $node = Node::create(['type' => 'page', 'title' => 'Shown title']);
    $node->save();
    $build = $this->container->get('entity_type.manager')->getViewBuilder('node')->view($node);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Shown title', $html);
  }

  /**
   * A refusal names the way on.
   *
   * Seen in the framework's model runs on beta32: a section or block asked
   * for before Layout Builder was on got "Display for node.page not found"
   * 17 times, and a field block by a wrong id got "not found" with a list
   * tool that does not name the field blocks. Neither said what to call.
   */
  public function testARefusalNamesTheWayOn(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_code', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_code', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Code'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_layout_builder.layout_builder');

    // No display saved yet, and then a display with Layout Builder off.
    $this->assertStringContainsString('mcp_layout_enable', $service->addSection('node', 'page', 'layout_onecol', 0)['error']);
    $this->container->get('entity_display.repository')->getViewDisplay('node', 'page')->save();
    $this->assertStringContainsString('mcp_layout_enable', $service->addBlock('node', 'page', 0, 'content', 'field_code')['error']);

    // A type that is not there says which ones are.
    $this->assertStringContainsString('Its types: page.', $service->addSection('node', 'pages', 'layout_onecol', 0)['error']);

    $this->assertTrue($service->enableLayoutBuilder('node', 'page')['success']);
    $section = $service->addSection('node', 'page', 'layout_onecol', 0);
    $this->assertTrue($section['success'], (string) ($section['error'] ?? ''));
    $delta = $section['data']['delta'];

    // The ids the models wrote for one field.
    foreach (['field_code', 'field_block:page:field_code', 'entity_field:page:field_code', 'field_block:node.field_code'] as $wrong) {
      $result = $service->addBlock('node', 'page', $delta, 'content', $wrong);
      $this->assertFalse($result['success'], $wrong);
      $this->assertStringContainsString('field_block:node:page:field_code', $result['error'], $wrong);
    }
    $this->assertTrue($service->addBlock('node', 'page', $delta, 'content', 'field_block:node:page:field_code')['success']);
  }

  /**
   * A new section says its regions and how a field goes in.
   *
   * Two models made a two-column section and put a block in it, but never
   * the field the task named: nothing said a field is a block until a
   * wrong id was tried (framework run of 2026-11-27).
   */
  public function testASectionSaysHowAFieldGoesIn(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'book', 'name' => 'Book'])->save();
    FieldStorageConfig::create(['field_name' => 'field_written_by', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_written_by', 'entity_type' => 'node', 'bundle' => 'book', 'label' => 'Written by'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_layout_builder.layout_builder');
    $this->assertTrue($service->enableLayoutBuilder('node', 'book')['success']);

    $section = $service->addSection('node', 'book', 'layout_twocol_section', 0);
    $this->assertTrue($section['success'], (string) ($section['error'] ?? ''));
    $this->assertSame(['first', 'second'], $section['data']['regions'] ?? NULL);
    $this->assertStringContainsString('field_block:node:book:field_written_by', $section['data']['message'], 'The answer did not say how a field goes in.');
  }

}
