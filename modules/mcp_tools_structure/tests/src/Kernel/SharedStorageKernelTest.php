<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A field name another bundle has already is that field's type.
 *
 * One field name is one storage per entity type, and the storage holds the
 * type. Asked for another type on a second bundle, the tool added the
 * field with the old type and said nothing, so the model went on with a
 * field it did not ask for.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class SharedStorageKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * Calls the tool as a model does: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function add(array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_structure_add_field');
    foreach ($input + ['entity_type' => 'node'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * Another type on a second bundle is refused; the same type is added.
   */
  public function testTheStorageDecidesTheType(): void {
    [$ok, $message] = $this->add(['bundle' => 'article', 'field_name' => 'subtitle', 'field_type' => 'string', 'label' => 'Subtitle']);
    $this->assertTrue($ok, $message);

    [$ok, $message] = $this->add(['bundle' => 'page', 'field_name' => 'subtitle', 'field_type' => 'integer', 'label' => 'Subtitle']);
    $this->assertFalse($ok, 'A field of the old type was added for another type: ' . $message);
    $this->assertNull(FieldConfig::loadByName('node', 'page', 'field_subtitle'));
    $this->assertStringContainsString('string', $message);
    $this->assertStringContainsString('article', $message);

    [$ok, $message] = $this->add(['bundle' => 'page', 'field_name' => 'subtitle', 'field_type' => 'string', 'label' => 'Subtitle']);
    $this->assertTrue($ok, $message);
    $this->assertNotNull(FieldConfig::loadByName('node', 'page', 'field_subtitle'));
  }

  /**
   * A reference to another kind of thing is another field too.
   */
  public function testAReferenceKeepsItsTarget(): void {
    [$ok, $message] = $this->add(['bundle' => 'article', 'field_name' => 'related', 'field_type' => 'entity_reference', 'target_type' => 'node', 'label' => 'Related']);
    $this->assertTrue($ok, $message);

    [$ok, $message] = $this->add(['bundle' => 'page', 'field_name' => 'related', 'field_type' => 'entity_reference', 'target_type' => 'taxonomy_term', 'label' => 'Related']);
    $this->assertFalse($ok, 'A reference to content was added for terms: ' . $message);
    $this->assertStringContainsString('node', $message);

    // Without a target, the field points where its storage points.
    [$ok, $message] = $this->add(['bundle' => 'article', 'field_name' => 'topics', 'field_type' => 'entity_reference', 'target_type' => 'taxonomy_term', 'label' => 'Topics']);
    $this->assertTrue($ok, $message);
    [$ok, $message] = $this->add(['bundle' => 'page', 'field_name' => 'topics', 'field_type' => 'entity_reference', 'label' => 'Topics']);
    $this->assertTrue($ok, $message);
    $this->assertSame('default:taxonomy_term', FieldConfig::loadByName('node', 'page', 'field_topics')->getSetting('handler'));
  }

}
