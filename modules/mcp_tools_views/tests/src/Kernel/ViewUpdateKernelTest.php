<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_views\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;

/**
 * A view is changed after it was made: content type, sort, count, path.
 *
 * The tools could make a view but not change it. A model that made a list
 * with no content type filter could only delete it, which asks a person
 * first, and made a second view under another id (framework run of
 * 2026-11-27).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_views')]
final class ViewUpdateKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'views', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_views',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('node', ['node_access']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'mcp_tools']);
    // A user who may see all content and change views (ActsAsSiteAdminTrait).
    $this->actAsSiteAdmin();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    foreach (['news' => 3, 'event' => 2] as $type => $count) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
      for ($i = 1; $i <= $count; $i++) {
        Node::create(['type' => $type, 'title' => ucfirst($type) . " $i", 'status' => 1])->save();
      }
    }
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
   * The titles a display of the view shows, as stored now.
   *
   * @return string[]
   *   The titles, in the view's order.
   */
  private function shown(string $viewId, string $displayId = 'page_1'): array {
    $this->container->get('entity_type.manager')->getStorage('view')->resetCache();
    $executable = View::load($viewId)->getExecutable();
    $executable->setDisplay($displayId);
    $executable->execute();
    return array_map(static fn($row) => $row->_entity->label(), $executable->result);
  }

  /**
   * Each change shows in what the view lists.
   */
  public function testAViewIsChanged(): void {
    [$ok, $said] = $this->call('mcp_create_content_list_view', ['id' => 'latest', 'label' => 'Latest', 'page_path' => '/latest']);
    $this->assertTrue($ok, $said);
    $this->assertCount(5, $this->shown('latest'), 'The list without a type shows all content.');

    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'latest', 'content_type' => 'news', 'sort' => 'title_desc']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['News 3', 'News 2', 'News 1'], $this->shown('latest'));

    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'latest', 'items_per_page' => 2, 'label' => 'Latest news', 'page_path' => '/news-list']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['News 3', 'News 2'], $this->shown('latest'));
    $view = View::load('latest');
    $this->assertSame('Latest news', $view->label());
    $this->assertSame('news-list', $view->getDisplay('page_1')['display_options']['path']);

    // An empty content type takes the filter away.
    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'latest', 'content_type' => '', 'items_per_page' => 0]);
    $this->assertTrue($ok, $said);
    $this->assertCount(5, $this->shown('latest'));
  }

  /**
   * What cannot work is refused, with the way on, and nothing is saved.
   */
  public function testWhatCannotWorkIsRefused(): void {
    $this->call('mcp_create_content_list_view', ['id' => 'latest', 'label' => 'Latest', 'block' => TRUE]);
    $before = View::load('latest')->toArray();

    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'latest', 'content_type' => 'nope']);
    $this->assertFalse($ok);
    $this->assertStringContainsString('news', $said, 'The content types there are were not named.');

    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'latest', 'sort' => 'random']);
    $this->assertFalse($ok);
    $this->assertStringContainsString('newest', $said);

    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'latest', 'page_path' => '/latest']);
    $this->assertFalse($ok, 'A path was set on a view with no page.');
    $this->assertStringContainsString('mcp_add_view_display', $said);

    [$ok, $said] = $this->call('mcp_update_view', ['id' => 'nope', 'items_per_page' => 3]);
    $this->assertFalse($ok);

    [$ok] = $this->call('mcp_update_view', ['id' => 'latest']);
    $this->assertFalse($ok, 'A call with nothing to change said it changed it.');

    $this->container->get('entity_type.manager')->getStorage('view')->resetCache();
    $this->assertSame($before['display'], View::load('latest')->toArray()['display'], 'A refused change was saved.');
  }

  /**
   * A view's page does not take another page of the site.
   *
   * A view's page takes the route at its path: one at /user/login took
   * the sign-in page, one at /node/% every content page (audit of
   * 1.0.0-beta43).
   */
  public function testAPageDoesNotTakeAnotherPageOfTheSite(): void {
    $this->container->get('router.builder')->rebuild();
    $views = $this->container->get('mcp_tools_views.views');
    $made = $views->createView('signin', 'Sign in', 'node_field_data', ['page_path' => '/user/login']);
    $this->assertSame('PATH_TAKEN', $made['code'] ?? NULL, 'A view took the sign-in page: ' . json_encode($made));
    $this->assertNull(View::load('signin'));

    $made = $views->createView('news_page', 'News', 'node_field_data', ['page_path' => '/news-page']);
    $this->assertTrue($made['success'], json_encode($made));
    $this->container->get('router.builder')->rebuild();
    // Its own path is no other page.
    $same = $views->updateView('news_page', ['page_path' => '/news-page']);
    $this->assertTrue($same['success'], json_encode($same));
    $this->assertSame('PATH_TAKEN', $views->updateView('news_page', ['page_path' => '/node/%'])['code'] ?? NULL, 'A view took every content page.');
    $this->assertSame('PATH_TAKEN', $views->addDisplay('news_page', 'page', ['path' => 'user/password'])['code'] ?? NULL);
  }

}
