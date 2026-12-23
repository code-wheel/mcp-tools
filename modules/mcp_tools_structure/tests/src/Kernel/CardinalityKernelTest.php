<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A field that takes no values is refused, with what to give instead.
 *
 * A model gave cardinality 0 for "as many as one likes" (framework run of
 * 2026-11-27). The field was made with room for nothing, the answer said
 * it was made, and the first content with a value was refused with "This
 * collection should contain exactly 0 elements".
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class CardinalityKernelTest extends KernelTestBase {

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
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * Calls a tool: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * Scaffold refuses before it makes the type; -1 and 3 are taken.
   */
  public function testScaffoldRefusesAFieldOfNoValues(): void {
    $field = ['name' => 'field_written_by', 'label' => 'Written by', 'type' => 'string', 'cardinality' => 0];
    [$ok, $said] = $this->call('mcp_structure_scaffold_content_type', ['id' => 'book', 'label' => 'Book', 'include_body' => FALSE, 'fields' => [$field]]);
    $this->assertFalse($ok, 'A field that takes no values was made: ' . $said);
    $this->assertStringContainsString('-1', $said, 'The way to say "no limit" was not given.');
    $this->assertNull(NodeType::load('book'), 'The type was made before the field was refused.');

    [$ok, $said] = $this->call('mcp_structure_scaffold_content_type', ['id' => 'book', 'label' => 'Book', 'include_body' => FALSE, 'fields' => [['cardinality' => -1] + $field]]);
    $this->assertTrue($ok, $said);
    $this->assertSame(-1, FieldStorageConfig::loadByName('node', 'field_written_by')->getCardinality());
  }

  /**
   * Add field refuses 0 and other numbers below -1 alike.
   */
  public function testAddFieldRefusesAFieldOfNoValues(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    foreach ([0, -2] as $cardinality) {
      [$ok, $said] = $this->call('mcp_structure_add_field', ['bundle' => 'page', 'field_name' => 'tags_text', 'field_type' => 'string', 'label' => 'Tags', 'cardinality' => $cardinality]);
      $this->assertFalse($ok, "Cardinality $cardinality was taken: $said");
      $this->assertStringContainsString('-1 for no limit', $said, "Cardinality $cardinality was refused for another reason: $said");
      $this->assertNull(FieldStorageConfig::loadByName('node', 'field_tags_text'));
    }
    [$ok, $said] = $this->call('mcp_structure_add_field', ['bundle' => 'page', 'field_name' => 'tags_text', 'field_type' => 'string', 'label' => 'Tags', 'cardinality' => 3]);
    $this->assertTrue($ok, $said);
    $this->assertSame(3, FieldStorageConfig::loadByName('node', 'field_tags_text')->getCardinality());
  }

}
