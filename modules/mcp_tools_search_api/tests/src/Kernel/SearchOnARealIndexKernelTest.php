<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_search_api\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Item\Field;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Search API on a real index: a database server, pages, a user who reads.
 *
 * The module's other tests run the service against mocks. Here pages are
 * indexed, searched by a user who may not see them all, and the index is
 * cleared again.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_search_api')]
final class SearchOnARealIndexKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // CI builds a site without Search API; the contrib check of the harness
    // runs this on a site that has it.
    if (!$this->container->get('extension.list.module')->exists('search_api_db')) {
      $this->markTestSkipped('Needs search_api in the codebase (the full test site has it).');
    }
    $this->enableModules(['search_api', 'search_api_db', 'mcp_tools_search_api']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'search_api', 'search_api_db', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    Server::create([
      'id' => 'db',
      'name' => 'Database',
      'status' => TRUE,
      'backend' => 'search_api_db',
      'backend_config' => ['database' => 'default:default', 'min_chars' => 3, 'matching' => 'words'],
    ])->save();
    $index = Index::create([
      'id' => 'pages',
      'name' => 'Pages',
      'status' => TRUE,
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'server' => 'db',
      'options' => ['index_directly' => FALSE, 'cron_limit' => 50],
      // As a real index has it: SQLite compares words case by case.
      'processor_settings' => ['ignorecase' => ['all_fields' => TRUE, 'weights' => ['preprocess_index' => -20, 'preprocess_query' => -20]]],
    ]);
    $title = new Field($index, 'title');
    $title->setType('text');
    $title->setPropertyPath('title');
    $title->setDatasourceId('entity:node');
    $title->setLabel('Title');
    $index->addField($title);
    $index->save();
    // A user who may see published pages only.
    $this->setUpCurrentUser([], ['access content']);
  }

  /**
   * Pages are indexed, found as the user may see them, and cleared again.
   */
  public function testIndexSearchAndClear(): void {
    foreach (['Apple pie' => 1, 'Apple tart' => 1, 'Banana bread' => 1, 'Apple secret' => 0] as $title => $status) {
      Node::create(['type' => 'page', 'title' => $title, 'status' => $status])->save();
    }
    $service = $this->container->get('mcp_tools_search_api.search_api_service');
    // Indexing is for who may administer the index; the search below is a
    // reader's.
    $reader = $this->container->get('current_user')->getAccount();
    // A reader may not index, reindex or clear: "administer search_api".
    foreach (['index' => fn() => $service->indexItems('pages'), 'reindex' => fn() => $service->reindexIndex('pages'), 'clear' => fn() => $service->clearIndex('pages')] as $what => $call) {
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A reader could $what the index: " . json_encode($result));
    }
    $this->setCurrentUser($this->createUser(['administer search_api']));

    $indexed = $service->indexItems('pages');
    $this->assertTrue($indexed['success'], json_encode($indexed));
    $this->assertSame([4, 0, TRUE], [$indexed['items_indexed'], $indexed['remaining'], $indexed['is_complete']]);

    $this->setCurrentUser($reader);
    $found = $service->search('pages', 'apple');
    $this->assertTrue($found['success'], json_encode($found));
    $labels = array_column($found['data']['items'], 'label');
    sort($labels);
    $this->assertSame(['Apple pie', 'Apple tart'], $labels, 'The unpublished page was shown, or a published one is missing: ' . json_encode($found['data']));
    $this->assertSame([3, 1], [$found['data']['total'], $found['data']['not_shown']]);
    $this->assertFalse($found['data']['has_more'], 'has_more says there are more results, and every result was read: ' . json_encode($found['data']));

    // A page of one result: the second of the three is there to read.
    $first = $service->search('pages', 'apple', [], 1, 0);
    $this->assertTrue($first['data']['has_more']);

    $unknown = $service->search('pages', 'apple', ['nonsense' => 1]);
    $this->assertFalse($unknown['success']);

    $this->setCurrentUser($this->createUser(['administer search_api']));
    $cleared = $service->clearIndex('pages');
    $this->assertTrue($cleared['success'], json_encode($cleared));
    $this->assertSame(4, $cleared['items_to_reindex']);
    $this->assertSame(0, $service->search('pages', 'apple')['data']['total'], 'The index still finds pages after it was cleared.');
  }

}
