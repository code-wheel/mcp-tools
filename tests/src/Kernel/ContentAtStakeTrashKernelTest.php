<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Content in the trash counts as content at stake: a restore brings it back.
 *
 * Trash hides trashed items from every entity query. A count that did not
 * look past it found no content, and a config delete took the trashed
 * items' values in config-only mode.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ContentAtStakeTrashKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'filter', 'text', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure', 'trash'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Note'])->save();
    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write'])
      ->set('access.config_only_mode', TRUE)
      ->set('access.config_only_allowed_write_kinds', ['config'])
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * A trashed node's type and field are not deleted in config-only mode.
   */
  #[IgnoreDeprecations]
  public function testTrashedContentCounts(): void {
    $node = Node::create(['type' => 'page', 'title' => 'In the trash', 'field_note' => 'A value']);
    $node->save();
    $node->delete();
    $visible = (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->count()->execute();
    $this->assertSame(0, $visible, 'The node is not in the trash, or the trash does not hide it.');

    $this->assertFalse($this->container->get('mcp_tools_structure.field')->deleteField('node', 'page', 'field_note')['success']);
    $this->assertFalse($this->container->get('mcp_tools_structure.content_type')->deleteContentType('page', TRUE)['success']);
    $this->assertNotNull(FieldConfig::loadByName('node', 'page', 'field_note'));
  }

}
