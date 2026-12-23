<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Revisions of content a user may not see stay unseen.
 *
 * Drupal gives "view all revisions" on the permission alone: its history
 * page shows dates, authors and log messages, and a revision's content
 * only with "view revision", which also asks whether the user may see the
 * content. The tools listed every revision's title and compared field
 * text on the permission alone, so a user who may not see an unpublished
 * page of someone else read its drafts (local security review,
 * 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class RevisionAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content'];

  /**
   * The other user's unpublished page.
   */
  private Node $node;

  /**
   * Its first revision's ID.
   */
  private int $first;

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
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    // uid 1, then the owner, then the reader.
    $this->createUser();
    $owner = $this->createUser();
    $this->node = Node::create(['type' => 'article', 'title' => 'Merger plan', 'uid' => $owner->id(), 'status' => 0]);
    $this->node->save();
    $this->first = (int) $this->node->getRevisionId();
    $this->node->setTitle('Merger plan with Acme, secret');
    $this->node->setNewRevision(TRUE);
    $this->node->save();
    $this->setUpCurrentUser([], ['access content', 'view article revisions', 'mcp_tools use content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $this->assertFalse($this->node->access('view'), 'The reader may see the page after all.');
  }

  /**
   * Calls a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * The list gives what Drupal's history page gives, and no titles.
   */
  public function testTheListShowsNoTitles(): void {
    [$ok, $said, $data] = $this->call('mcp_content_list_revisions', ['nid' => (int) $this->node->id()]);
    $this->assertTrue($ok, 'Drupal lets this user see the history: ' . $said);
    $this->assertCount(2, $data['revisions'] ?? []);
    $everything = $said . json_encode($data);
    $this->assertStringNotContainsString('Merger plan', $everything, 'The list gave titles of a page the user may not see.');
  }

  /**
   * Comparing gives no field text of a page the user may not see.
   */
  public function testTheCompareIsRefused(): void {
    [$ok, $said, $data] = $this->call('mcp_content_compare_revisions', [
      'nid' => (int) $this->node->id(),
      'from' => $this->first,
      'to' => (int) $this->node->getRevisionId(),
    ]);
    $this->assertFalse($ok, 'The compare gave the content of a page the user may not see.');
    $this->assertStringNotContainsString('Merger plan', $said . json_encode($data));
  }

}
