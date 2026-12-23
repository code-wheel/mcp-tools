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
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The migration tools read and write only what the user may on the site.
 *
 * The export's query is access-checked, and on a site without node access
 * modules that leaves unpublished content in: Drupal decides it by each
 * item's own view access, which the export never asked. A reader exported
 * other people's unpublished pages, and the names of what they referenced.
 * An import made content of a type its user may not make, and an undo
 * deleted what its user may not delete.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_migration')]
final class MigrationFollowsDrupalAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'dblog', 'update',
    'migrate', 'migrate_plus', 'tool', 'mcp_tools', 'mcp_tools_migration',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'taxonomy', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_see', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_see', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'See'])->save();
    // User 1 is not one of the users below.
    $this->createUser();
  }

  /**
   * The migration service.
   */
  private function service(): object {
    return $this->container->get('mcp_tools_migration.migration');
  }

  /**
   * A reader exports what they may see, and the names of nothing else.
   */
  public function testTheExportIsWhatTheUserMaySee(): void {
    $author = $this->createUser(['access content']);
    $secret = Node::create(['type' => 'article', 'title' => 'Not out yet', 'status' => 0, 'uid' => $author->id()]);
    $secret->save();
    Node::create(['type' => 'article', 'title' => 'Out', 'status' => 1, 'uid' => $author->id(), 'field_see' => $secret->id()])->save();

    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $export = $this->service()->exportToJson('article', 100, 0, ['references' => 'names']);
    $this->assertTrue($export['success'], json_encode($export));
    $this->assertSame(['Out'], array_column($export['data']['items'], 'title'), 'Another person\'s unpublished page was exported: ' . json_encode($export['data']));
    $this->assertSame(1, $export['data']['not_shown']);
    $this->assertNull($export['data']['next_offset']);
    $this->assertStringNotContainsString('Not out yet', json_encode($export['data']), 'The name of an unpublished page went out as a reference.');
  }

  /**
   * An import makes only what its user may make; an undo deletes the same.
   */
  public function testImportAndUndoAskDrupal(): void {
    $items = [['title' => 'First'], ['title' => 'Second']];

    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $refused = $this->service()->importFromJson('article', $items, 'title');
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'Content of a type its user may not make was imported: ' . json_encode($refused));
    $this->assertSame([], Node::loadMultiple());

    $this->setCurrentUser($this->createUser(['access content', 'create article content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $made = $this->service()->importFromJson('article', $items, 'title');
    $this->assertTrue($made['success'], json_encode($made));
    $this->assertCount(2, Node::loadMultiple());

    $undo = $this->service()->rollbackImport($made['data']['import_id']);
    $this->assertSame('ACCESS_DENIED', $undo['code'] ?? NULL, 'An undo deleted content its user may not delete: ' . json_encode($undo));
    $this->assertStringContainsString('Nothing was undone', $undo['error']);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertCount(2, Node::loadMultiple());

    $this->setCurrentUser($this->createUser(['access content', 'delete any article content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->assertTrue($this->service()->rollbackImport($made['data']['import_id'])['success']);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame([], Node::loadMultiple());
  }

  /**
   * An import updates only what its user may edit, and sets only fields
   * the user may set.
   *
   * A rerun of an import updates what an earlier run made, by anyone, and
   * a row matched by uuid updates that item: an export imported back. With
   * create access alone a user overwrote other people's content that way,
   * and set its published status (review of 2026-12-05).
   */
  public function testAnImportUpdatesOnlyWhatItsUserMayEdit(): void {
    $author = $this->createUser(['access content', 'create article content', 'edit own article content']);
    $theirs = Node::create(['type' => 'article', 'title' => 'Theirs', 'status' => 1, 'uid' => $author->id()]);
    $theirs->save();
    $this->setCurrentUser($author);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $first = $this->service()->importFromJson('article', [['title' => 'Made by the author']], 'title');
    $this->assertTrue($first['success'], json_encode($first));

    $this->setCurrentUser($this->createUser(['access content', 'create article content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $byUuid = $this->service()->importFromJson('article', [['uuid' => $theirs->uuid(), 'title' => 'Overwritten']], 'uuid');
    $this->assertSame('ACCESS_DENIED', $byUuid['code'] ?? NULL, 'An import by uuid overwrote content its user may not edit: ' . json_encode($byUuid));
    $rerun = $this->service()->importFromJson('article', [['title' => 'Made by the author']], 'title');
    $this->assertSame('ACCESS_DENIED', $rerun['code'] ?? NULL, 'A rerun of another person\'s import changed what it made: ' . json_encode($rerun));
    $status = $this->service()->importFromJson('article', [['title' => 'Mine', 'status' => 0]], 'title');
    $this->assertSame('ACCESS_DENIED', $status['code'] ?? NULL, 'An import set the published status without "administer nodes": ' . json_encode($status));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('Theirs', Node::load($theirs->id())->label());
    $this->assertCount(2, Node::loadMultiple(), 'A refused import made or changed something.');
  }

}
