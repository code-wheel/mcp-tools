<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_content\Service\ContentService;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A call a tool itself refuses leaves a line in the audit log.
 *
 * The README says each refused call does. The policy's refusals and those
 * of a tool's access check did; a service that said no, for Drupal's access
 * or for a write limit, left nothing (audit before 1.0.0).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class RefusalsLeaveALineKernelTest extends KernelTestBase {

  use RunsToolsTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content',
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
    $this->createUser([], 'owner');
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.entity_access', TRUE)
      ->set('access.audit_logging', TRUE)
      ->save();
    $this->setUpCurrentUser([], ['access content', 'edit own page content', 'mcp_tools use content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The lines of the audit log, filled in.
   *
   * @return string[]
   *   In the order they were written.
   */
  private function lines(): array {
    $rows = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['message', 'variables'])->condition('type', 'mcp_tools')->orderBy('wid')->execute()->fetchAll();
    return array_map(static fn($row): string => strtr($row->message, array_map('strval', unserialize($row->variables, ['allowed_classes' => FALSE]))), $rows);
  }

  /**
   * Drupal's access, a write limit, a mistake, and a tool that breaks.
   */
  public function testWhatLeavesALine(): void {
    $mine = Node::create(['type' => 'page', 'title' => 'Mine', 'uid' => $this->container->get('current_user')->id(), 'status' => 1]);
    $mine->save();
    $theirs = Node::create(['type' => 'page', 'title' => 'Theirs', 'uid' => 1, 'status' => 1]);
    $theirs->save();
    $update = fn(Node $node, array $updates): bool => $this->runTool('mcp_update_content', ['nid' => (int) $node->id(), 'updates' => $updates])->getResult()->isSuccess();

    $this->assertFalse($update($theirs, ['title' => 'Taken']));
    $lines = $this->lines();
    $this->assertCount(1, $lines, 'A call Drupal\'s access refused left no line, or several: ' . implode("\n", $lines));
    $this->assertStringContainsString('refused_call on tool "mcp_update_content"', $lines[0]);
    $this->assertStringContainsString('"reason":"ACCESS_DENIED"', $lines[0]);
    $this->assertStringContainsString('Taken', $lines[0]);

    // A mistake is no refusal.
    $this->assertFalse($update($mine, ['no_such_field' => 'x']));
    $this->assertCount(1, $this->lines());

    // What worked has its own line, as before.
    $this->assertTrue($update($mine, ['title' => 'Mine, newer']));
    $lines = $this->lines();
    $this->assertCount(2, $lines);
    $this->assertStringContainsString('update_content', $lines[1]);

    $this->config('mcp_tools.settings')->set('rate_limiting.enabled', TRUE)->set('rate_limiting.max_writes_per_minute', 1)->save();
    $this->container->get('mcp_tools.rate_limiter')->resetLimits();
    $this->assertTrue($update($mine, ['title' => 'One']));
    $this->assertFalse($update($mine, ['title' => 'Two']));
    $lines = $this->lines();
    $this->assertCount(4, $lines, implode("\n", $lines));
    $this->assertStringContainsString('refused_call on tool "mcp_update_content"', $lines[3]);
  }

  /**
   * A tool that breaks leaves a line of a failure.
   */
  public function testAToolThatBreaks(): void {
    $broken = $this->createStub(ContentService::class);
    $broken->method('updateContent')->willThrowException(new \RuntimeException('The database went away.'));
    $this->container->set('mcp_tools_content.content', $broken);
    $this->assertFalse($this->runTool('mcp_update_content', ['nid' => 1, 'updates' => ['title' => 'x']])->getResult()->isSuccess());
    $lines = $this->lines();
    $this->assertCount(1, $lines, implode("\n", $lines));
    $this->assertStringContainsString('mcp_update_content', $lines[0]);
    $this->assertStringContainsString('The database went away.', $lines[0]);
  }

}
