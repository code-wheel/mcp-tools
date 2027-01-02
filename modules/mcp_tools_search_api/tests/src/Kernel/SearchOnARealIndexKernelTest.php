<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_search_api\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\search_api\Item\Field;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\search_api\Event\QueryPreExecuteEvent;
use Drupal\search_api\Event\SearchApiEvents;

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
    // The draft is not counted either: a guess at its words showed in the
    // count (the owner's decision of 2027-01-01; it was a total of 3 with 1
    // not shown).
    $this->assertSame([2, 0], [$found['data']['total'], $found['data']['not_shown']]);
    $this->assertFalse($found['data']['has_more'], 'has_more says there are more results, and every result was read: ' . json_encode($found['data']));

    // A page of one result: the second of the two is there to read.
    $first = $service->search('pages', 'apple', [], 1, 0);
    $this->assertTrue($first['data']['has_more']);
    $second = $service->search('pages', 'apple', [], 1, 1);
    $this->assertCount(1, $second['data']['items']);
    $this->assertFalse($second['data']['has_more']);
    // Without words the drafts are not counted either, on any page.
    foreach ([[25, 0], [1, 0], [1, 2]] as [$limit, $offset]) {
      $all = $service->search('pages', '', [], $limit, $offset)['data'];
      $this->assertSame([3, 0], [$all['total'], $all['not_shown']], "Limit $limit, offset $offset.");
    }

    $unknown = $service->search('pages', 'apple', ['nonsense' => 1]);
    $this->assertFalse($unknown['success']);

    $this->setCurrentUser($this->createUser(['administer search_api']));
    $cleared = $service->clearIndex('pages');
    $this->assertTrue($cleared['success'], json_encode($cleared));
    $this->assertSame(4, $cleared['items_to_reindex']);
    $this->assertSame(0, $service->search('pages', 'apple')['data']['total'], 'The index still finds pages after it was cleared.');
  }


  /**
   * A field the user may not view is not searched, filtered or quoted.
   */
  public function testAHiddenFieldTellsNothing(): void {
    $this->enableModules(['field_lock_test']);
    FieldStorageConfig::create(['field_name' => 'field_salary', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_salary', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    $index = Index::load('pages');
    foreach (['salary' => 'text', 'salary_exact' => 'string'] as $id => $type) {
      $field = new Field($index, $id);
      $field->setType($type);
      $field->setPropertyPath('field_salary');
      $field->setDatasourceId('entity:node');
      $field->setLabel($id);
      $index->addField($field);
    }
    $index->addProcessor(\Drupal::getContainer()->get('search_api.plugin_helper')->createProcessorPlugin($index, 'highlight', ['excerpt_always' => TRUE]));
    $index->save();
    Node::create(['type' => 'page', 'title' => 'Apple farmer', 'status' => 1, 'field_salary' => 'ninety thousand'])->save();

    $reader = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->createUser(['administer search_api']));
    $service = $this->container->get('mcp_tools_search_api.search_api_service');
    $this->assertTrue($service->indexItems('pages')['success']);
    $this->setCurrentUser($reader);

    // Shown to who may view it.
    $found = $service->search('pages', '');
    $this->assertStringContainsString('ninety', $found['data']['items'][0]['excerpt'] ?? '', json_encode($found));
    $this->assertCount(1, $service->search('pages', 'apple', ['salary_exact' => 'ninety thousand'])['data']['items']);

    $this->container->get('state')->set('field_lock_test.hidden', ['field_salary']);
    $found = $service->search('pages', '');
    $this->assertCount(1, $found['data']['items'], json_encode($found));
    $this->assertStringNotContainsString('ninety', json_encode($found), 'The excerpt quotes a hidden field.');
    $this->assertSame(0, $service->search('pages', 'ninety')['data']['total'], 'A hidden field is searched.');
    $filtered = $service->search('pages', 'apple', ['salary_exact' => 'ninety thousand']);
    $this->assertFalse($filtered['success'], 'A filter on a hidden field: ' . json_encode($filtered));
    $this->assertSame('ACCESS_DENIED', $filtered['code'] ?? NULL);
  }

  /**
   * A field that is hidden on one item only is not searched on that item.
   *
   * Field Permissions can show a field on one's own content alone. Asked
   * for the field without an item, Drupal says yes: the search found the
   * item by the hidden value, and gave its title.
   */
  public function testAFieldHiddenOnOneItemTellsNothing(): void {
    $this->enableModules(['field_lock_test']);
    FieldStorageConfig::create(['field_name' => 'field_salary', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_salary', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    $index = Index::load('pages');
    $field = new Field($index, 'salary');
    $field->setType('text');
    $field->setPropertyPath('field_salary');
    $field->setDatasourceId('entity:node');
    $field->setLabel('Salary');
    $index->addField($field)->save();
    $ids = [];
    foreach (['Quince grower', 'Quince seller'] as $title) {
      $node = Node::create(['type' => 'page', 'title' => $title, 'status' => 1, 'field_salary' => 'ninety thousand']);
      $node->save();
      $ids[] = (int) $node->id();
    }
    $reader = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->createUser(['administer search_api']));
    $service = $this->container->get('mcp_tools_search_api.search_api_service');
    $this->assertTrue($service->indexItems('pages')['success']);
    $this->setCurrentUser($reader);
    $labels = static function (array $found): array {
      $labels = array_column($found['data']['items'] ?? [], 'label');
      sort($labels);
      return $labels;
    };
    $this->assertSame(['Quince grower', 'Quince seller'], $labels($service->search('pages', 'ninety')));

    $this->container->get('state')->set('field_lock_test.hidden_on', ['field_salary' => [$ids[1]]]);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    $this->assertSame(['Quince grower'], $labels($service->search('pages', 'ninety')), 'An item was found by a value hidden on it.');
    // Found by what the user may view, it is still found.
    $this->assertSame(['Quince grower', 'Quince seller'], $labels($service->search('pages', 'quince')));
    $this->assertSame([], array_values(array_diff(['Quince grower', 'Quince seller'], $labels($service->search('pages', '')))));
  }

  /**
   * The counts do not tell what a hidden field holds, nor does the order.
   *
   * The item itself was left out, and was still in the total: a search for
   * a word of its title and a guess at the hidden value said 1 or 0.
   */
  public function testTheCountsTellNothingOfAHiddenField(): void {
    $this->enableModules(['field_lock_test']);
    FieldStorageConfig::create(['field_name' => 'field_salary', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_salary', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    $index = Index::load('pages');
    foreach (['salary' => ['text', 'field_salary'], 'nid' => ['integer', 'nid']] as $id => [$type, $path]) {
      $field = new Field($index, $id);
      $field->setType($type);
      $field->setPropertyPath($path);
      $field->setDatasourceId('entity:node');
      $field->setLabel($id);
      $index->addField($field);
    }
    $index->save();
    $hidden = [];
    foreach (range(1, 12) as $n) {
      $node = Node::create(['type' => 'page', 'title' => "Quince seller $n", 'status' => 1, 'field_salary' => 'ninety quince quince quince quince']);
      $node->save();
      $hidden[] = (int) $node->id();
    }
    Node::create(['type' => 'page', 'title' => 'Quince quince grower', 'status' => 1, 'field_salary' => 'twenty'])->save();
    $draft = Node::create(['type' => 'page', 'title' => 'Medlar plan', 'status' => 0]);
    $draft->save();
    $reader = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->createUser(['administer search_api']));
    $service = $this->container->get('mcp_tools_search_api.search_api_service');
    $this->assertTrue($service->indexItems('pages')['success']);
    $this->setCurrentUser($reader);
    $this->container->get('state')->set('field_lock_test.hidden_on', ['field_salary' => $hidden]);
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();

    $answer = static function (string $keywords, array $filters, int $limit, int $offset) use ($service): array {
      $found = $service->search('pages', $keywords, $filters, $limit, $offset);
      return array_intersect_key($found['data'] ?? $found, ['items' => 1, 'total' => 1, 'not_shown' => 1, 'has_more' => 1, 'error' => 1]);
    };
    // Every page of the answer, the one after the last too.
    foreach ([[25, 0], [1, 0], [1, 5], [0, 0], [5, 20]] as [$limit, $offset]) {
      $at = "limit $limit, offset $offset";
      $this->assertSame($answer('seller eighty', [], $limit, $offset), $answer('seller ninety', [], $limit, $offset), "By the words alone, $at.");
      $this->assertSame($answer('eighty', ['nid' => $hidden[0]], $limit, $offset), $answer('ninety', ['nid' => $hidden[0]], $limit, $offset), "With a filter on one item, $at.");
      // Nor by a word to leave out: the item that was not there told.
      foreach (['seller -%s', '-%s', 'seller -"%s quince"'] as $words) {
        foreach ([[], ['nid' => $hidden[0]]] as $filters) {
          $this->assertSame($answer(sprintf($words, 'eighty'), $filters, $limit, $offset), $answer(sprintf($words, 'ninety'), $filters, $limit, $offset), "Left out: $words, $at, filters " . json_encode($filters));
        }
      }
      // Nor what a draft says, by words alone: nothing is found, also where
      // a word of it is to be left out.
      foreach (['medlar', 'medlar plan', 'medlar -plan', 'medlar -eighty', 'medlar -medlar', 'plan'] as $words) {
        $this->assertSame($answer('eighty', [], $limit, $offset), $answer($words, [], $limit, $offset), "A draft by the words $words, $at.");
      }
      // Nor with a filter on it.
      $this->assertSame($answer('eighty', ['nid' => $draft->id()], $limit, $offset), $answer('medlar', ['nid' => $draft->id()], $limit, $offset), "With a filter on a draft, $at.");
    }

    // What may be seen is counted, on every page alike, in the order of the
    // fields that may be seen; and not with a query for each item.
    $queries = 0;
    $this->container->get('event_dispatcher')->addListener('search_api.query_pre_execute', static function () use (&$queries): void {
      $queries++;
    });
    $all = $service->search('pages', 'quince')['data'];
    $this->assertLessThanOrEqual(3, $queries);
    $this->assertSame([13, 0, FALSE], [$all['total'], $all['not_shown'], $all['has_more']]);
    $this->assertSame('Quince quince grower', $all['items'][0]['label']);
    $labels = [];
    foreach ([0, 5, 10] as $offset) {
      $page = $service->search('pages', 'quince', [], 5, $offset)['data'];
      $this->assertSame([13, $offset < 10], [$page['total'], $page['has_more']]);
      $labels = array_merge($labels, array_column($page['items'], 'label'));
    }
    $this->assertSame(array_column($all['items'], 'label'), $labels);

    // Words to leave out work on what may be seen: a title, a shown value.
    foreach (['quince -grower' => 12, 'quince -twenty' => 12, 'quince -seller' => 1, 'quince -seller -grower' => 0, 'quince -eighty' => 13] as $words => $count) {
      $found = $service->search('pages', $words)['data'];
      $this->assertSame([$count, $count], [$found['total'], count($found['items'])], $words);
    }
  }

  /**
   * A result of more than 200 has the backend's count, and right pages.
   */
  public function testALargeResult(): void {
    Node::create(['type' => 'page', 'title' => 'Fig secret', 'status' => 0])->save();
    foreach (range(1, 205) as $n) {
      Node::create(['type' => 'page', 'title' => "Fig tree $n", 'status' => 1])->save();
    }
    foreach (['Fig tart', 'Fig tart with cream'] as $title) {
      Node::create(['type' => 'page', 'title' => $title, 'status' => 1])->save();
    }
    $reader = $this->container->get('current_user')->getAccount();
    $admin = $this->createUser(['administer search_api']);
    $service = $this->container->get('mcp_tools_search_api.search_api_service');

    // At 200 results what may not be viewed is not counted; from 201 on the
    // count is the backend's. One call indexes 200 at most.
    foreach ([200 => 199, 1 => 201, 7 => 208] as $more => $total) {
      $this->setCurrentUser($admin);
      $this->assertSame($more, $service->indexItems('pages', $more)['items_indexed']);
      $this->setCurrentUser($reader);
      $this->assertSame($total, $service->search('pages', 'fig', [], 10, 20)['data']['total'], "$more more.");
    }

    foreach (['fig' => 207, 'fig -tart' => 205] as $words => $count) {
      $labels = [];
      foreach ([0, 100, 200] as $offset) {
        $page = $service->search('pages', $words, [], 100, $offset)['data'];
        $at = "$words, offset $offset";
        $this->assertSame([208, $offset < 200], [$page['total'], $page['has_more']], $at);
        // What is left out of a page is said, so that a short page is not
        // taken for the last.
        $this->assertSame(min(100, 208 - $offset), count($page['items']) + $page['not_shown'], $at);
        $labels = array_merge($labels, array_column($page['items'], 'label'));
      }
      $this->assertCount($count, array_unique($labels), $words);
      $this->assertNotContains('Fig secret', $labels, $words);
    }
    $this->assertNotContains('Fig tart', $labels);
  }

  /**
   * A search asks for one fixed order, so that pages do not overlap.
   *
   * Equal matches came in the database's own order, which may differ from
   * page to page: in drupal.org's tests of beta56 the second page repeated
   * the first (MySQL sorts that way when its sort buffer is small).
   */
  public function testEqualMatchesHaveAFixedOrder(): void {
    $sorts = [];
    $this->container->get('event_dispatcher')->addListener(SearchApiEvents::QUERY_PRE_EXECUTE, static function (QueryPreExecuteEvent $event) use (&$sorts): void {
      $sorts[] = $event->getQuery()->getSorts();
    });
    $service = $this->container->get('mcp_tools_search_api.search_api_service');
    foreach (['plum', ''] as $words) {
      $sorts = [];
      $this->assertTrue($service->search('pages', $words, [], 5, 5)['success']);
      $this->assertNotSame([], $sorts);
      foreach ($sorts as $sort) {
        $this->assertSame(['search_api_relevance' => 'DESC', 'search_api_id' => 'ASC'], $sort, "Words: '$words'.");
      }
    }
  }

  /**
   * An index without text fields takes no words.
   *
   * The backend drops a word that is too short, and then finds all there
   * is: that looked like a match, and was counted with the drafts.
   */
  public function testWordsNeedATextField(): void {
    $index = Index::load('pages');
    $field = new Field($index, 'nid');
    $field->setType('integer');
    $field->setPropertyPath('nid');
    $field->setDatasourceId('entity:node');
    $field->setLabel('ID');
    $index->addField($field);
    $index->removeField('title');
    $index->save();
    foreach (['Apple pie' => 1, 'Apple tart' => 1, 'Apple secret' => 0] as $title => $status) {
      Node::create(['type' => 'page', 'title' => $title, 'status' => $status])->save();
    }
    $reader = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->createUser(['administer search_api']));
    $service = $this->container->get('mcp_tools_search_api.search_api_service');
    $this->assertTrue($service->indexItems('pages')['is_complete']);
    $this->setCurrentUser($reader);

    foreach (['a', 'apple', '-a'] as $words) {
      foreach ([[25, 0], [1, 0], [1, 5], [0, 0]] as [$limit, $offset]) {
        $found = $service->search('pages', $words, [], $limit, $offset);
        $this->assertFalse($found['success'], "The words $words: " . json_encode($found));
        $this->assertStringContainsString('no text field', $found['error']);
      }
    }
    foreach ([[25, 0], [1, 0], [1, 5]] as [$limit, $offset]) {
      $found = $service->search('pages', '', [], $limit, $offset)['data'];
      $this->assertSame([2, 0], [$found['total'], $found['not_shown']]);
    }
  }

}
