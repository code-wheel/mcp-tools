<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_views\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\views\Views;
use Drupal\user\Entity\User;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\Plugin\views\field\Broken;

/**
 * A view the tools create is a view Views can run.
 *
 * Creating a view only wrote config, and no test ever ran one. So the sort
 * values the tools document were not understood, a view of terms broke on
 * its first query, and a field such as "body" gave a view that could not be
 * shown.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_views')]
final class ViewCreationKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'taxonomy',
    'views',
    'dblog',
    'update',
    'tool',
    'mcp_tools',
    'mcp_tools_views',
  ];

  /**
   * The views service under test.
   *
   * @var \Drupal\mcp_tools_views\Service\ViewsService
   */
  private $service;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'mcp_tools']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->service = $this->container->get('mcp_tools_views.views');
    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
  }

  /**
   * The sort of the default display, as "field ORDER".
   */
  private function storedSort(string $viewId): string {
    $sorts = View::load($viewId)->getDisplay('default')['display_options']['sorts'] ?? [];
    $parts = [];
    foreach ($sorts as $sort) {
      $parts[] = $sort['table'] . '.' . $sort['field'] . ' ' . $sort['order'];
    }
    return implode(', ', $parts);
  }

  /**
   * Runs every display of a view and returns the field handlers it used.
   */
  private function runView(string $viewId): array {
    $handlers = [];
    foreach (array_keys(View::load($viewId)->get('display')) as $displayId) {
      $executable = View::load($viewId)->getExecutable();
      $executable->setDisplay($displayId);
      $executable->execute();
      $handlers = $executable->field;
    }
    return $handlers;
  }

  /**
   * The four sort values the tools document do what they say.
   */
  public function testDocumentedSortValues(): void {
    $expected = [
      'newest' => 'node_field_data.created DESC',
      'oldest' => 'node_field_data.created ASC',
      'title' => 'node_field_data.title ASC',
      'changed' => 'node_field_data.changed DESC',
    ];
    foreach ($expected as $sort => $stored) {
      $result = $this->service->createView('sort_' . $sort, 'Sort ' . $sort, 'node_field_data', ['sort' => $sort]);
      $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
      $this->assertSame($stored, $this->storedSort('sort_' . $sort), $sort);
      $this->runView('sort_' . $sort);
    }
  }

  /**
   * A sort as a field and an order is taken as the sort it names.
   *
   * A model gave 'created:DESC', was refused, and said it was done (the
   * framework's jobs on beta33, 2026-11-26). The form names one sort.
   */
  public function testASortAsFieldAndOrder(): void {
    $expected = [
      'created:DESC' => 'node_field_data.created DESC',
      'title asc' => 'node_field_data.title ASC',
      'changed DESC' => 'node_field_data.changed DESC',
    ];
    foreach ($expected as $sort => $stored) {
      $id = 'sort_' . substr(md5($sort), 0, 6);
      $result = $this->service->createView($id, 'Sort', 'node_field_data', ['sort' => $sort]);
      $this->assertTrue($result['success'], $sort . ': ' . ($result['error'] ?? ''));
      $this->assertSame($stored, $this->storedSort($id), $sort);
    }
    $refused = $this->service->createView('sort_bad', 'Sort', 'node_field_data', ['sort' => 'weight:DESC']);
    $this->assertFalse($refused['success'], 'A field no sort has was taken.');
    $this->assertStringContainsString('title_desc', $refused['error'], 'The sorts there are were not all named.');
  }

  /**
   * A sort value nobody knows is refused, not replaced by another.
   */
  public function testUnknownSortIsRefused(): void {
    $result = $this->service->createView('sort_nope', 'Sort nope', 'node_field_data', ['sort' => 'sideways']);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('sideways', $result['error']);
    $this->assertNull(View::load('sort_nope'));
  }

  /**
   * A view of terms or users runs, with the sort its table can do.
   */
  public function testOtherBaseTablesRun(): void {
    // Terms have no "created" column. Asking for nothing gives a view
    // without a sort on it, not a broken query.
    $result = $this->service->createView('terms_plain', 'Terms', 'taxonomy_term_field_data', ['page_path' => '/terms-plain']);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertSame('', $this->storedSort('terms_plain'));
    $this->runView('terms_plain');

    // "title" means the name of a term or a user.
    $result = $this->service->createView('terms_named', 'Terms by name', 'taxonomy_term_field_data', ['sort' => 'title']);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertSame('taxonomy_term_field_data.name ASC', $this->storedSort('terms_named'));
    $this->runView('terms_named');

    $result = $this->service->createView('users_named', 'Users by name', 'users_field_data', ['sort' => 'title']);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertSame('users_field_data.name ASC', $this->storedSort('users_named'));
    $this->runView('users_named');

    // Asking terms for "newest" cannot work and says so.
    $result = $this->service->createView('terms_newest', 'Terms newest', 'taxonomy_term_field_data', ['sort' => 'newest']);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('created', $result['error']);
    $this->assertNull(View::load('terms_newest'));
  }

  /**
   * A field of the content type can be shown, an unknown one is refused.
   */
  public function testFieldsOfAContentType(): void {
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'news', 'label' => 'Note'])->save();

    $result = $this->service->createContentListView('news_list', 'News list', 'news', ['fields' => ['title', 'field_note']]);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));

    $handlers = $this->runView('news_list');
    $this->assertArrayHasKey('field_note', $handlers);
    foreach ($handlers as $id => $handler) {
      $this->assertNotInstanceOf(Broken::class, $handler, $id . ' has no handler');
    }
    $fields = View::load('news_list')->getDisplay('default')['display_options']['fields'];
    $this->assertSame('node__field_note', $fields['field_note']['table']);
    $this->assertSame('node_field_data', $fields['title']['table']);

    $result = $this->service->createContentListView('news_bad', 'News bad', 'news', ['fields' => ['title', 'field_nope']]);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('field_nope', $result['error']);
    $this->assertNull(View::load('news_bad'));
  }

  /**
   * A content list leads with a linked title, unless that is switched off.
   *
   * The tool has a "show title" input and says the title is always
   * included. Neither was true: the input did nothing, and a field list
   * without the title gave a list without it.
   */
  public function testTitleOfAContentList(): void {
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();

    $result = $this->service->createContentListView('with_title', 'With title', 'news', ['fields' => ['created']]);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $fields = View::load('with_title')->getDisplay('default')['display_options']['fields'];
    $this->assertSame(['title', 'created'], array_keys($fields));
    $this->assertTrue($fields['title']['settings']['link_to_entity'] ?? FALSE);
    $this->runView('with_title');

    $result = $this->service->createContentListView('no_title', 'No title', 'news', ['show_title' => FALSE]);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $fields = View::load('no_title')->getDisplay('default')['display_options']['fields'];
    $this->assertSame(['created'], array_keys($fields));
    $this->runView('no_title');
  }

  /**
   * Makes a content type with a number of published items.
   */
  private function publishedNews(int $count): void {
    $this->installSchema('node', ['node_access']);
    // A user who may see all content and make views (ActsAsSiteAdminTrait).
    $this->actAsSiteAdmin();
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    for ($i = 1; $i <= $count; $i++) {
      Node::create(['type' => 'news', 'title' => "News $i", 'status' => 1])->save();
    }
  }

  /**
   * Runs a tool the way a model calls it and says whether it worked.
   */
  private function callTool(string $name, array $input): void {
    // Not about who may: see ActsAsSiteAdminTrait.
    if ($this->container->get('current_user')->isAnonymous()) {
      $this->actAsSiteAdmin();
    }
    $tool = $this->container->get('plugin.manager.tool')->createInstance($name);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertTrue($tool->getResult()->isSuccess(), (string) $tool->getResult()->getMessage());
  }

  /**
   * How many rows one display of a view shows.
   */
  private function rowsShown(string $viewId, string $displayId): int {
    $executable = View::load($viewId)->getExecutable();
    $executable->setDisplay($displayId);
    $executable->execute();
    return count($executable->result);
  }

  /**
   * A content list's block shows the number of items it was given.
   *
   * The block wrote its own pager but did not say it had one, so Views took
   * the default display's: a block of 3 showed 10. And a block alone also
   * made a page at /<id>, though the tool says a page is made when a path
   * is given.
   */
  public function testABlockShowsTheNumberItWasGiven(): void {
    $this->publishedNews(13);

    $this->callTool('mcp_create_content_list_view', [
      'id' => 'news_block',
      'label' => 'News block',
      'content_type' => 'news',
      'block' => TRUE,
      'block_items' => 3,
    ]);
    $this->assertSame(3, $this->rowsShown('news_block', 'block_1'));
    $this->assertSame(['default', 'block_1'], array_keys(View::load('news_block')->get('display')));

    // With nothing asked, the list still gets a page, so it shows somewhere.
    $this->callTool('mcp_create_content_list_view', [
      'id' => 'news_page',
      'label' => 'News page',
      'content_type' => 'news',
    ]);
    $this->assertSame('news-page', View::load('news_page')->getDisplay('page_1')['display_options']['path']);

    // A view's block with no number of its own follows items_per_page.
    $this->callTool('mcp_create_view', [
      'id' => 'news_view_block',
      'label' => 'News view block',
      'block' => TRUE,
      'items_per_page' => 4,
    ]);
    $this->assertSame(4, $this->rowsShown('news_view_block', 'block_1'));
  }

  /**
   * "0 = all", as the three tools that take items_per_page say.
   *
   * Each tool dropped a 0 as if nothing was given, so the list showed 10.
   */
  public function testZeroItemsPerPageShowsAll(): void {
    $this->publishedNews(13);

    $this->callTool('mcp_create_content_list_view', [
      'id' => 'news_all',
      'label' => 'News all',
      'content_type' => 'news',
      'page_path' => '/news-all',
      'items_per_page' => 0,
    ]);
    $this->assertSame(13, $this->rowsShown('news_all', 'page_1'));

    $this->callTool('mcp_create_view', [
      'id' => 'view_all',
      'label' => 'View all',
      'page_path' => '/view-all',
      'items_per_page' => 0,
    ]);
    $this->assertSame(13, $this->rowsShown('view_all', 'page_1'));

    $this->callTool('mcp_add_view_display', [
      'view_id' => 'view_all',
      'display_type' => 'block',
      'items_per_page' => 0,
    ]);
    $this->assertSame(13, $this->rowsShown('view_all', 'block_1'));
  }

  /**
   * A base table Views has no data for is refused.
   */
  public function testBaseTableWithoutItsModule(): void {
    // The comment module is not installed here.
    $result = $this->service->createView('comments', 'Comments', 'comment_field_data');
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('comment_field_data', $result['error']);
    $this->assertNull(View::load('comments'));
  }

  /**
   * A new page of users is not open to anonymous visitors.
   *
   * A view had no access rule, and Views' default is none: a page of
   * users_field_data was a public list of user names.
   */
  public function testANewViewHasAnAccessRule(): void {
    $result = $this->service->createView('probe_people', 'People', 'users_field_data', ['page_path' => '/probe-people']);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $view = Views::getView('probe_people');
    $page = array_values(array_filter(array_keys($view->storage->get('display')), fn($id) => $id !== 'default'))[0];
    $anonymous = User::getAnonymousUser();
    $this->assertFalse($view->access($page, $anonymous), 'Anonymous visitors may see a new page of users.');
    $access = $view->storage->get('display')['default']['display_options']['access'];
    $this->assertSame(['type' => 'perm', 'options' => ['perm' => 'access user profiles']], $access);
    $this->assertSame('1', $view->storage->get('display')['default']['display_options']['filters']['status']['value']);
  }

  /**
   * A view's block can be placed with what the answer says.
   *
   * The answers listed the displays but not the block's plugin id, and a
   * model guessed 'view:newest_courses-block_1'. mcp_create_view had no
   * content type, so a model that took it made a list of every type, and
   * 'node' as the base table was refused (framework run of 2026-11-27).
   */
  public function testABlockViewSaysHowToPlaceIt(): void {
    $this->publishedNews(2);
    NodeType::create(['type' => 'event', 'name' => 'Event'])->save();
    Node::create(['type' => 'event', 'title' => 'Event 1', 'status' => 1])->save();
    $answer = function (string $tool, array $input): array {
      $instance = $this->container->get('plugin.manager.tool')->createInstance($tool);
      foreach ($input as $key => $value) {
        $instance->setInputValue($key, $value);
      }
      $instance->execute();
      $this->assertTrue($instance->getResult()->isSuccess(), (string) $instance->getResult()->getMessage());
      return $instance->getResult()->getContextValues() + ['message' => (string) $instance->getResult()->getMessage()];
    };

    $made = $answer('mcp_create_view', ['id' => 'newest_news', 'label' => 'Newest news', 'base_table' => 'node', 'content_type' => 'news', 'block' => TRUE]);
    $this->assertSame('views_block:newest_news-block_1', $made['block_plugin_id'] ?? NULL);
    $this->assertStringContainsString('views_block:newest_news-block_1', $made['message']);
    $this->assertSame('node_field_data', View::load('newest_news')->get('base_table'));
    $executable = View::load('newest_news')->getExecutable();
    $executable->setDisplay('block_1');
    $executable->execute();
    $this->assertSame(['news'], array_values(array_unique(array_map(static fn($row) => $row->_entity->bundle(), $executable->result))), 'The view lists other types too.');

    $list = $answer('mcp_create_content_list_view', ['id' => 'event_list', 'label' => 'Events', 'content_type' => 'event', 'block' => TRUE]);
    $this->assertSame('views_block:event_list-block_1', $list['block_plugin_id'] ?? NULL);
    $this->container->get('plugin.manager.block')->clearCachedDefinitions();
    $this->assertTrue($this->container->get('plugin.manager.block')->hasDefinition($list['block_plugin_id']), 'The plugin id given is no block.');

    $added = $answer('mcp_add_view_display', ['view_id' => 'event_list', 'display_type' => 'block']);
    $this->assertSame('views_block:event_list-' . $added['display_id'], $added['block_plugin_id'] ?? NULL);
    $this->container->get('plugin.manager.block')->clearCachedDefinitions();
    $this->assertTrue($this->container->get('plugin.manager.block')->hasDefinition($added['block_plugin_id']), 'The plugin id given is no block.');
  }

}
