<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * How a field is shown can be set: formatter, label, order, hidden.
 *
 * No tool did it. The framework's jobs on beta32 named it first of the
 * work people do on a site that had no tool. The page is rendered, so a
 * setting that is stored but not used is caught.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class FieldDisplayKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update',
    'layout_discovery', 'layout_builder',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    foreach (['field_code' => 'Code label', 'field_note' => 'Note label'] as $name => $label) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'label' => $label])->save();
    }
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls the tool as a model does: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function display(array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_set_field_display');
    foreach ($input + ['bundle' => 'page'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * The page of a node of the bundle, as HTML.
   */
  private function page(): string {
    $this->container->get('entity_type.manager')->getStorage('entity_view_display')->resetCache();
    $node = Node::create(['type' => 'page', 'title' => 'Shown', 'field_code' => 'XYZ-123', 'field_note' => 'NOTE-9']);
    $node->save();
    $build = $this->container->get('entity_type.manager')->getViewBuilder('node')->view($node);
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Formatter, label, order and hidden do what they say on the page.
   */
  public function testAFieldIsShownAsAsked(): void {
    // A short name works as the field tools take it.
    [$ok, $said] = $this->display(['field_name' => 'code', 'formatter' => 'string', 'label' => 'above', 'weight' => 2]);
    $this->assertTrue($ok, $said);
    [$ok, $said] = $this->display(['field_name' => 'field_note', 'formatter' => 'string', 'label' => 'hidden', 'weight' => 1]);
    $this->assertTrue($ok, $said);
    $html = $this->page();
    $this->assertStringContainsString('XYZ-123', $html);
    $this->assertStringContainsString('Code label', $html);
    $this->assertStringContainsString('NOTE-9', $html);
    $this->assertStringNotContainsString('Note label', $html, 'A hidden label was shown.');
    $this->assertLessThan(strpos($html, 'XYZ-123'), strpos($html, 'NOTE-9'), 'The lower weight did not come first.');
    // The answer gives the order, so a model need not guess it.
    $this->assertLessThan(strpos($said, 'field_code'), strpos($said, 'field_note'), $said);

    [$ok, $said] = $this->display(['field_name' => 'field_code', 'hidden' => TRUE]);
    $this->assertTrue($ok, $said);
    $this->assertStringNotContainsString('XYZ-123', $this->page(), 'A hidden field was shown.');
  }

  /**
   * What cannot work is refused, with the way on, and nothing is saved.
   */
  public function testWhatCannotWorkIsRefused(): void {
    $before = $this->container->get('entity_display.repository')->getViewDisplay('node', 'page')->toArray()['content'] ?? [];

    // A formatter of another field type names the ones that fit.
    [$ok, $said] = $this->display(['field_name' => 'field_code', 'formatter' => 'image']);
    $this->assertFalse($ok, $said);
    $this->assertStringContainsString('string', $said);

    [$ok, $said] = $this->display(['field_name' => 'field_nope', 'label' => 'hidden']);
    $this->assertFalse($ok, $said);
    $this->assertStringContainsString('field_code', $said);

    [$ok, $said] = $this->display(['field_name' => 'field_code', 'label' => 'sideways']);
    $this->assertFalse($ok, $said);

    // A view mode with no settings of its own uses the default display.
    [$ok, $said] = $this->display(['field_name' => 'field_code', 'view_mode' => 'teaser', 'label' => 'hidden']);
    $this->assertFalse($ok, $said);
    $this->assertStringContainsString('default', $said);

    $this->container->get('entity_type.manager')->getStorage('entity_view_display')->resetCache();
    $this->assertSame($before, $this->container->get('entity_display.repository')->getViewDisplay('node', 'page')->toArray()['content'] ?? []);

    // With Layout Builder on, the layout decides what is shown.
    $this->container->get('entity_display.repository')->getViewDisplay('node', 'page')->enableLayoutBuilder()->save();
    [$ok, $said] = $this->display(['field_name' => 'field_code', 'label' => 'hidden']);
    $this->assertFalse($ok, 'A display setting Layout Builder does not use said success.');
    $this->assertStringContainsString('mcp_layout_', $said);
  }

  /**
   * The formatter's own settings can be set; a key it does not have cannot.
   *
   * The answer gives the formatter's summary, the line Manage display shows,
   * so a setting that falls back is seen.
   */
  public function testTheFormatterSettingsCanBeSet(): void {
    [$ok, $said] = $this->display(['field_name' => 'field_code', 'formatter' => 'string', 'settings' => ['link_to_entity' => TRUE]]);
    $this->assertTrue($ok, $said);
    $component = $this->container->get('entity_display.repository')->getViewDisplay('node', 'page')->getComponent('field_code');
    $this->assertTrue($component['settings']['link_to_entity']);
    $this->assertMatchesRegularExpression('#<a [^>]*href="[^"]*node/\d+"[^>]*>XYZ-123</a>#', $this->page(), 'The value was not linked.');
    // The formatter's own summary, in whatever words this Drupal uses.
    $summary = $this->container->get('entity_display.repository')->getViewDisplay('node', 'page')->getRenderer('field_code')->settingsSummary();
    $this->assertNotEmpty($summary);
    $this->assertStringContainsString(strip_tags((string) reset($summary)), $said);

    [$ok, $said] = $this->display(['field_name' => 'field_code', 'settings' => ['nope' => 1]]);
    $this->assertFalse($ok, 'A setting the formatter does not have was stored.');
    $this->assertStringContainsString('link_to_entity', $said);
  }

}
