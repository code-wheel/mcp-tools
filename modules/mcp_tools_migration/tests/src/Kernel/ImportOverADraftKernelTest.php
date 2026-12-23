<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_migration\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An import run again does not write past a draft that waits.
 *
 * A second run updates what the first made. Where an editor's draft waits
 * on such an item, the update of what is live was public at once and the
 * draft was left behind it (lead 6 of the second look, 2026-11-28). That
 * row is refused with the way on; the other rows run.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_migration')]
final class ImportOverADraftKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'workflows', 'content_moderation', 'dblog', 'update',
    'migrate', 'migrate_plus', 'tool', 'mcp_tools', 'mcp_tools_migration',
  ];

  /**
   * The row with a waiting draft is refused; the other is updated.
   */
  public function testARowWithAWaitingDraftIsRefused(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'article'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $import = $this->container->get('mcp_tools_migration.migration');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');

    $first = $import->importFromJson('article', [['id' => 'a', 'title' => 'One'], ['id' => 'b', 'title' => 'Two', 'field_related' => 'a']], 'id');
    $this->assertTrue($first['success'], json_encode($first));
    $one = (int) array_key_first($storage->loadByProperties(['title' => 'One']));

    // A person publishes "One", then works on a draft of it.
    $node = $storage->load($one);
    $node->set('moderation_state', 'published');
    $node->setNewRevision(TRUE);
    $node->save();
    $node->setTitle('One, edited by a person');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();
    $draft = (int) $storage->getLatestRevisionId($one);

    $second = $import->importFromJson('article', [['id' => 'a', 'title' => 'One v2'], ['id' => 'b', 'title' => 'Two v2', 'field_related' => 'a']], 'id');
    $said = json_encode($second);
    $storage->resetCache();
    $this->assertSame('One', $storage->load($one)->getTitle(), 'The import wrote past the draft that waits: ' . $said);
    $this->assertSame($draft, (int) $storage->getLatestRevisionId($one), 'The draft was left behind a newer revision.');
    $this->assertStringContainsString('draft', $said, 'The answer does not say why the row was left.');
    $this->assertSame(1, $second['data']['failed_count'] ?? NULL, $said);
    $two = $storage->loadByProperties(['title' => 'Two v2']);
    $this->assertNotEmpty($two, 'The other row was not updated: ' . $said);
    // A reference to the row that was left still names its item (cloud
    // review, 2026-11-28: it was looked up as a title, and refused).
    $this->assertSame($one, (int) reset($two)->get('field_related')->target_id, 'The reference to the row that was left lost its item: ' . $said);

    // A plan says the same, and writes nothing.
    $plan = $import->importFromJson('article', [['id' => 'a', 'title' => 'One v3']], 'id', ['dry_run' => TRUE]);
    $this->assertSame(1, $plan['data']['failed_count'] ?? NULL, json_encode($plan));
  }

}
