<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_workspaces\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\Invoker;
use Drupal\workspaces\Entity\Workspace;

/**
 * A staged write with the undo journal on works, and can be undone.
 *
 * The journal keeps a record of each call. Saved inside the workspace a
 * call is staged in, core refused it (only some types may be saved in a
 * workspace), and the content save it belonged to went with it: with both
 * modules on, every staged write failed (local security review,
 * 2026-11-28). The record is about the call, not the content: it is
 * saved wherever the call runs.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_workspaces')]
final class StagedWithUndoKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'workspaces', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_undo', 'mcp_tools_workspaces',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('workspace');
    $this->installEntitySchema('mcp_tool_call');
    $this->installSchema('node', ['node_access']);
    $this->container->get('module_handler')->loadInclude('workspaces', 'install');
    $this->installSchema('workspaces', array_keys(workspaces_schema()));
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_undo', 'mcp_tools_workspaces']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    Workspace::create(['id' => 'stage', 'label' => 'Stage'])->save();
    $this->config('mcp_tools_workspaces.settings')->set('workspace', 'stage')->save();
  }

  /**
   * The write is staged and the call is in the journal.
   */
  public function testAStagedWriteIsJournaled(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Live', 'status' => 1]);
    $node->save();
    $nid = (int) $node->id();
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_update_content');
    $invocation = $this->container->get('mcp_tools.tool_policy')->run($definition, ['nid' => $nid, 'updates' => ['title' => 'Staged']], new Invoker('test'));
    $result = $invocation->getResult();
    $this->assertTrue($result->isSuccess(), 'A staged write failed with the journal on: ' . McpToolsToolBase::plainMessage($result->getMessage()));
    $title = $this->container->get('workspaces.manager')->executeInWorkspace('stage', function () use ($nid): string {
      $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
      return (string) Node::load($nid)->label();
    });
    $this->assertSame('Staged', $title);
    $calls = $this->container->get('entity_type.manager')->getStorage('mcp_tool_call')->loadMultiple();
    $this->assertNotEmpty($calls, 'The call is not in the journal.');
  }

}
