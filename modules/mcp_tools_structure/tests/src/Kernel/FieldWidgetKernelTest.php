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
 * How a field is edited: widget, its settings, order, hidden.
 *
 * The display tool set how a field is shown; the edit form had no tool
 * (the form display lead of 2026-11-26). Hiding a required field with no
 * default from the form leaves a form that cannot be saved: refused.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class FieldWidgetKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update',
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
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    foreach (['field_code' => FALSE, 'field_note' => FALSE, 'field_must' => TRUE] as $name => $required) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'page', 'label' => $name, 'required' => $required])->save();
      $this->container->get('entity_display.repository')->getFormDisplay('node', 'page')->setComponent($name, ['type' => 'string_textfield'])->save();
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
  private function widget(array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_set_field_widget');
    foreach ($input + ['bundle' => 'page'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * The edit form of a new page, as Drupal builds it.
   */
  private function form(): array {
    $this->container->get('entity_type.manager')->getStorage('entity_form_display')->resetCache();
    return $this->container->get('entity.form_builder')->getForm(Node::create(['type' => 'page']));
  }

  /**
   * Widget settings, order and hidden do what they say on the form.
   */
  public function testAFieldIsEditedAsAsked(): void {
    // A short name works as the field tools take it.
    [$ok, $said] = $this->widget(['field_name' => 'code', 'widget' => 'string_textfield', 'settings' => ['placeholder' => 'Code here'], 'weight' => 5]);
    $this->assertTrue($ok, $said);
    [$ok, $said] = $this->widget(['field_name' => 'field_note', 'weight' => 1]);
    $this->assertTrue($ok, $said);
    $form = $this->form();
    $this->assertSame('Code here', $form['field_code']['widget'][0]['value']['#placeholder'] ?? NULL);
    $this->assertLessThan($form['field_code']['#weight'], $form['field_note']['#weight'], 'The lower weight did not come first.');
    $this->assertLessThan(strpos($said, 'field_code'), strpos($said, 'field_note'), 'The answer did not give the order: ' . $said);

    [$ok, $said] = $this->widget(['field_name' => 'field_note', 'hidden' => TRUE]);
    $this->assertTrue($ok, $said);
    $this->assertArrayNotHasKey('field_note', $this->form(), 'A hidden field was on the form.');
  }

  /**
   * What cannot work is refused, with the way on, and nothing is saved.
   */
  public function testWhatCannotWorkIsRefused(): void {
    [$ok, $said] = $this->widget(['field_name' => 'field_code', 'widget' => 'boolean_checkbox']);
    $this->assertFalse($ok, 'A widget that does not fit a text field was taken.');
    $this->assertStringContainsString('string_textfield', $said, 'The widgets that fit were not named.');

    [$ok, $said] = $this->widget(['field_name' => 'field_code', 'settings' => ['nope' => 1]]);
    $this->assertFalse($ok);
    $this->assertStringContainsString('placeholder', $said, 'The widget\'s settings were not named.');

    [$ok, $said] = $this->widget(['field_name' => 'field_must', 'hidden' => TRUE]);
    $this->assertFalse($ok, 'A required field with no default was hidden from the form.');
    $this->assertArrayHasKey('field_must', $this->form());

    [$ok, $said] = $this->widget(['field_name' => 'field_code', 'form_mode' => 'compact', 'weight' => 3]);
    $this->assertFalse($ok, 'A form mode with no settings of its own was changed.');

    [$ok, $said] = $this->widget(['field_name' => 'field_gone', 'weight' => 3]);
    $this->assertFalse($ok);
    $this->assertStringContainsString('field_code', $said, 'The fields there are were not named.');
  }

}
