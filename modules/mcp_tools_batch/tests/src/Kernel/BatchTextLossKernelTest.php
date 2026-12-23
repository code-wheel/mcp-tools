<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_batch\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A batch says what a text format does not show of each item's text.
 *
 * beta32 made the content tools say it. The batch tools write the same
 * fields through the same code, and their answer said only how many items
 * were done.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_batch')]
final class BatchTextLossKernelTest extends KernelTestBase {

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
    'mcp_tools_batch',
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
      'filters' => ['filter_html' => ['status' => TRUE, 'settings' => ['allowed_html' => '<p> <a href hreflang> <strong>', 'filter_html_help' => FALSE, 'filter_html_nofollow' => FALSE]]],
    ])->save();
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full'])->save();
    $this->createUser();
    $this->setUpCurrentUser([], ['access content', 'create page content', 'edit any page content', 'use text format basic_html']);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->set('access.read_only_mode', FALSE)->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Each item that loses something is named, the others are not.
   */
  public function testTheAnswerSaysWhatEachItemLoses(): void {
    $batch = $this->container->get('mcp_tools_batch.batch');
    $message = static fn(array $result): string => (string) ($result['data']['message'] ?? $result['error']);

    $result = $batch->createMultipleContent('page', [
      ['title' => 'A', 'fields' => ['field_text' => ['value' => '<table><tr><td>x</td></tr></table>', 'format' => 'basic_html']]],
      ['title' => 'B', 'fields' => ['field_text' => ['value' => '<p>fine <strong>b</strong></p>', 'format' => 'basic_html']]],
      ['title' => 'C', 'fields' => ['field_text' => ['value' => '<h1>Top</h1>', 'format' => 'basic_html']]],
    ]);
    $said = $message($result);
    $this->assertSame(3, $result['data']['created_count'] ?? NULL, $said);
    foreach (['Item 0:', '<table>', '<td>', 'Item 2:', '<h1>', 'field_text'] as $part) {
      $this->assertStringContainsString($part, $said);
    }
    $this->assertStringNotContainsString('Item 1:', $said);

    $fine = (int) $result['data']['created'][1]['nid'];
    $said = $message($batch->updateMultipleContent([
      ['nid' => $fine, 'fields' => ['field_text' => ['value' => '<iframe src="/x"></iframe>', 'format' => 'full_html']]],
    ]));
    $this->assertStringContainsString("'full_html' cannot be used here", $said);
    $this->assertStringContainsString('<iframe>', $said);

    // A title change says nothing about a text it did not give.
    $this->assertStringNotContainsString('text format', $message($batch->updateMultipleContent([
      ['nid' => $fine, 'fields' => ['title' => 'B2']],
    ])));
  }

}
