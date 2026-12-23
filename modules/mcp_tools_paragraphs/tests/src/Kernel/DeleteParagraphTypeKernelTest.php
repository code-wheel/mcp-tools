<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_paragraphs\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\views\Entity\View;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A paragraph type in use is not deleted, with force or without.
 *
 * With force the tool deleted the type and said its paragraphs were
 * deleted. They stayed, of a type that was gone, inside the content that
 * holds them. Paragraphs' own form refuses a type in use: the paragraphs
 * have to come out of that content first.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_paragraphs')]
final class DeleteParagraphTypeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'file', 'node', 'dblog', 'update',
    'entity_reference_revisions', 'paragraphs',
    'tool', 'mcp_tools', 'mcp_tools_paragraphs',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'text', 'label' => 'Text'])->save();
    ParagraphsType::create(['id' => 'unused', 'label' => 'Unused'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls the tool as a model does: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function delete(string $id): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_paragraphs_delete_type');
    $tool->setInputValue('id', $id);
    $tool->setInputValue('force', TRUE);
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * Force does not leave paragraphs of a type that is gone.
   */
  public function testATypeInUseStays(): void {
    $paragraph = Paragraph::create(['type' => 'text']);
    $paragraph->save();

    [$ok, $message] = $this->delete('text');
    $this->assertFalse($ok, 'The type was deleted while a paragraph uses it: ' . $message);
    $this->assertNotNull(ParagraphsType::load('text'));
    $this->assertNotNull(Paragraph::load($paragraph->id()));
    $this->assertStringContainsString('1 paragraph', $message);

    // A type nothing uses is deleted as before.
    [$ok, $message] = $this->delete('unused');
    $this->assertTrue($ok, $message);
    $this->assertNull(ParagraphsType::load('unused'));
  }

  /**
   * A field that takes paragraphs of the type is changed, and it says so.
   *
   * Drupal takes the type out of the field's allowed types when the type
   * is deleted. The answer said "deleted successfully" and no more.
   */
  public function testAFieldThatTakesTheTypeIsNamed(): void {
    FieldStorageConfig::create(['field_name' => 'field_parts', 'entity_type' => 'node', 'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'paragraph']])->save();
    FieldConfig::create([
      'field_name' => 'field_parts',
      'entity_type' => 'node',
      'bundle' => 'page',
      'label' => 'Parts',
      'settings' => ['handler' => 'default:paragraph', 'handler_settings' => ['target_bundles' => ['unused' => 'unused', 'text' => 'text']]],
    ])->save();

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_paragraphs_delete_type');
    $this->assertStringContainsString('field.field.node.page.field_parts', (string) $tool->reasonToAsk(['id' => 'unused']), 'The question before the delete does not name the field that takes the type.');

    $result = $this->container->get('mcp_tools_paragraphs.paragraphs')->deleteParagraphType('unused');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertContains('field.field.node.page.field_parts', array_merge($result['data']['changed'], $result['data']['also_deleted']), 'The field that took the type was changed with it, and the answer does not say so: ' . json_encode($result));
    $field = FieldConfig::loadByName('node', 'page', 'field_parts');
    $this->assertNotNull($field);
    $this->assertArrayNotHasKey('unused', $field->getSetting('handler_settings')['target_bundles'] ?? []);
  }

  /**
   * A view of a paragraph field goes with its last field, and it says so.
   *
   * A view depends on a field's storage. Drupal deletes the storage with
   * the last field, and the view with it. mcp_paragraphs_delete_field said
   * "deleted" and no more, and nobody was asked about the view first.
   */
  public function testAViewOfTheFieldIsNamed(): void {
    $this->enableModules(['views']);
    // A new container: the scopes of the session are set on this one.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    FieldStorageConfig::create(['field_name' => 'field_caption', 'entity_type' => 'paragraph', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_caption', 'entity_type' => 'paragraph', 'bundle' => 'text', 'label' => 'Caption'])->save();
    View::create([
      'id' => 'captions',
      'label' => 'Captions',
      'base_table' => 'paragraphs_item_field_data',
      'display' => ['default' => ['id' => 'default', 'display_plugin' => 'default', 'display_title' => 'Default', 'position' => 0, 'display_options' => []]],
      'dependencies' => ['enforced' => ['config' => ['field.storage.paragraph.field_caption']]],
    ])->save();

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_paragraphs_delete_field');
    $this->assertStringContainsString('views.view.captions', (string) $tool->reasonToAsk(['bundle' => 'text', 'field_name' => 'field_caption']), 'The question before the delete of the field does not name the view of it.');
    $this->assertNull($tool->reasonToAsk(['bundle' => 'text', 'field_name' => 'field_nothing']));

    $result = $this->container->get('mcp_tools_paragraphs.paragraphs')->deleteField('text', 'field_caption');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertNull(View::load('captions'), 'Drupal no longer deletes a view with the storage of its field: this test no longer shows what it is for.');
    $this->assertContains('views.view.captions', $result['data']['also_deleted'] ?? [], 'The view went with the field, and the answer does not say so: ' . json_encode($result));
    $this->assertStringContainsString('views.view.captions', $result['data']['message']);
  }

}
