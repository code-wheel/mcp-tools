<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The answer says what a text format does not show of a text.
 *
 * A table, a heading or a whole format was lost and the answer was plain
 * success: ten of fourteen kinds of text in Basic HTML.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class TextLossKernelTest extends KernelTestBase {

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
    'dblog',
    'update',
    'tool',
    'mcp_tools',
    'mcp_tools_content',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Text'])->save();
    FilterFormat::create([
      'format' => 'basic_html',
      'name' => 'Basic',
      'filters' => ['filter_html' => ['status' => TRUE, 'settings' => ['allowed_html' => '<p> <a href hreflang> <h2 id> <strong>', 'filter_html_help' => FALSE, 'filter_html_nofollow' => FALSE]]],
    ])->save();
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full'])->save();
    $this->createUser();
    $this->setUpCurrentUser([], ['access content', 'create page content', 'edit any page content', 'use text format basic_html']);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->set('access.read_only_mode', FALSE)->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Create and update say it; what is let through is not mentioned.
   */
  public function testTheAnswerSaysWhatIsLost(): void {
    $content = $this->container->get('mcp_tools_content.content');
    $message = static fn(array $result): string => (string) ($result['data']['message'] ?? $result['error']);

    $said = $message($content->createContent('page', 'A', ['text' => '<h1>Top</h1><table><tr><td>x</td></tr></table><p class="lead" style="color:red">y</p>']));
    foreach (["'basic_html'", '<h1>', '<table>', '<td>', 'class on <p>', 'style on <p>', 'field_text'] as $part) {
      $this->assertStringContainsString($part, $said);
    }
    $this->assertStringNotContainsString('<tbody>', $said);

    $fine = $content->createContent('page', 'B', ['text' => '<h2 id="a">Head</h2><p>1 < 2 <a href="/x">in</a> <strong>b</strong></p>']);
    $this->assertStringNotContainsString('text format', $message($fine));

    $said = $message($content->updateContent((int) $fine['data']['nid'], ['field_text' => ['value' => '<iframe src="/x"></iframe>', 'format' => 'full_html']]));
    $this->assertStringContainsString("'full_html' cannot be used here", $said);
    $this->assertStringContainsString('<iframe>', $said);

    // A title change says nothing about a text it did not give.
    $this->assertStringNotContainsString('text format', $message($content->updateContent((int) $fine['data']['nid'], ['title' => 'C'])));
  }

  /**
   * Markdown shown as typed, and images the format will not show, are said.
   *
   * The probe of 2026-11-24 found both unsaid: Markdown in an HTML format
   * reads as "## Plan" on the page, and "Restrict images to this site"
   * puts an error mark where an image is not a file of the site.
   */
  public function testMarkdownAndImagesNotShownAreSaid(): void {
    $format = FilterFormat::load('basic_html');
    $format->setFilterConfig('filter_html', ['status' => TRUE, 'settings' => ['allowed_html' => '<p> <a href> <h2> <strong> <img src alt>', 'filter_html_help' => FALSE, 'filter_html_nofollow' => FALSE]]);
    $format->setFilterConfig('filter_html_image_secure', ['status' => TRUE]);
    $format->save();
    $content = $this->container->get('mcp_tools_content.content');
    $message = static fn(array $result): string => (string) ($result['data']['message'] ?? $result['error']);

    $said = $message($content->createContent('page', 'Plan', ['text' => "## Plan\n\n- one\n- two\n\nSee **this**."]));
    $this->assertStringContainsString('Markdown', $said);
    $this->assertStringContainsString('field_text', $said);
    // Plain words with a dash are not Markdown.
    $this->assertStringNotContainsString('Markdown', $message($content->createContent('page', 'Plain', ['text' => '<p>Open 9 - 5.</p>'])));

    // An image file of the site is shown (core's own, as a kernel test's
    // files are not under the web root); the other two are not.
    $said = $message($content->createContent('page', 'Pictures', ['text' => '<p>x</p><img src="/core/misc/druplicon.png" alt="ok"><img src="https://example.com/a.png" alt="a"><img src="/sites/default/files/missing.png" alt="b">']));
    $this->assertStringContainsString('https://example.com/a.png', $said);
    $this->assertStringContainsString('missing.png', $said);
    $this->assertStringNotContainsString('druplicon', $said);
    $this->assertStringContainsString('mcp_upload_file', $said);
  }

  /**
   * A format without a list of tags loses nothing.
   */
  public function testFormatThatLetsAllThroughSaysNothing(): void {
    $this->setUpCurrentUser([], ['access content', 'create page content', 'use text format full_html']);
    $result = $this->container->get('mcp_tools_content.content')->createContent('page', 'D', ['text' => ['value' => '<table><tr><td>x</td></tr></table>', 'format' => 'full_html']]);
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertStringNotContainsString('text format', $result['data']['message']);
  }

}
